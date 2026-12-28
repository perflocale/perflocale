<?php
/**
 * Abstract machine translation provider.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\MachineTranslation;

use PerfLocale\Helper;
use PerfLocale\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/SendGate.php';

/**
 * Base of the machine translation providers: guarded requests, retries with backoff, the circuit breaker and usage
 * counting.
 */
abstract class AbstractProvider implements ProviderInterface {

	/**
	 * Code of a send refused because no AI provider is connected (no HTTP status, so no provider's answer has it).
	 *
	 * @since 1.0.8.3
	 */
	public const NO_PROVIDER = 3452;

	/**
	 * Error codes or types of a 429 that mean the account has no credit, not a rate limit (OpenAI and compatibles).
	 */
	private const NO_CREDIT = [ 'insufficient_quota', 'credit_balance_exhausted' ];

	/**
	 * Plugin settings.
	 *
	 * @var Settings
	 */
	protected readonly Settings $settings;

	/**
	 * Characters translated in current session.
	 *
	 * @var int
	 */
	protected int $session_usage = 0;

	/**
	 * Breaker key of a 2xx response whose body is not yet proven usable ('' for none).
	 *
	 * @var string
	 */
	private string $pending_success_key = '';

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Plugin settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * A language code in lowercase dash form ('en_US', 'EN-US' => 'en-us'); providers apply their own rules on top.
	 *
	 * @param string $code Input language code.
	 * @return string Lowercased, dash-separated code.
	 */
	protected function normalize_language_code( string $code ): string {
		return strtolower( str_replace( '_', '-', trim( $code ) ) );
	}

	/**
	 * A language code's base ISO 639-1 form, for providers that take no variants.
	 *
	 * @param string $code Input language code.
	 * @return string Base ISO 639-1 code in lowercase.
	 */
	protected function base_language_code( string $code ): string {
		$normalized = $this->normalize_language_code( $code );

		if ( strpos( $normalized, '-' ) !== false ) {
			return explode( '-', $normalized, 2 )[0];
		}

		return $normalized;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $format 'html' (default) or 'text' (no entity escaping, for plain-text destinations). Not on
	 *   ProviderInterface: that would fatal third-party implementations, which ignore an extra argument.
	 */
	public function translate_batch( array $texts, string $source_lang, string $target_lang, bool $fast_fail = false, string $format = 'html' ): array {
		return $this->without_blank(
			$texts,
			function ( array $sent ) use ( $source_lang, $target_lang, $fast_fail, $format ): array {
				$results = [];

				foreach ( $sent as $i => $text ) {
					try {
						$results[] = $this->translate( $text, $source_lang, $target_lang, $fast_fail, $format );
					} catch ( \RuntimeException $e ) {
						throw ItemsFailedException::of( $e, $i, $i ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The provider's own exception, escaped where it was thrown.
					}
				}

				return $results;
			},
			$format
		);
	}

	/**
	 * Whether translate_batch() sends a list per request (false: one request per text).
	 *
	 * @since 1.0.7.5
	 * @return bool
	 */
	public function batches_natively(): bool {
		return ( new \ReflectionMethod( $this, 'translate_batch' ) )->getDeclaringClass()->getName() !== self::class;
	}

	/**
	 * Sizes of the consecutive groups of $texts that translate_batch() sends in one request each.
	 *
	 * @internal TranslationService::send(): a job slice keeps each request's answers as they arrive.
	 * @since 1.0.8.3
	 * @param list<string> $texts Texts, before text_before_send.
	 * @return list<int>
	 */
	public function request_groups( array $texts ): array {
		if ( [] === $texts ) {
			return [];
		}

		return $this->batches_natively() ? [ count( $texts ) ] : array_fill( 0, count( $texts ), 1 );
	}

	/**
	 * Sizes of consecutive chunks of at most $max_texts texts and $max_size characters (or JSON bytes); a longer text goes alone.
	 *
	 * @param list<string> $texts     Texts.
	 * @param int          $max_texts Most texts per chunk.
	 * @param int          $max_size  Most characters per chunk.
	 * @param bool         $bytes     Measure each text's bytes in a JSON body instead (a limit on the request's size).
	 * @return list<int>
	 */
	protected static function chunk_sizes( array $texts, int $max_texts, int $max_size, bool $bytes = false ): array {
		$sizes = [];
		$count = 0;
		$used  = 0;

		foreach ( $texts as $text ) {
			$length = $bytes ? strlen( (string) wp_json_encode( (string) $text ) ) : \PerfLocale\Util\Utf8::length( (string) $text );

			if ( $count > 0 && ( $count >= $max_texts || $used + $length > $max_size ) ) {
				$sizes[] = $count;
				$count   = 0;
				$used    = 0;
			}

			++$count;
			$used += $length;
		}

		return $count > 0 ? [ ...$sizes, $count ] : $sizes;
	}

	/**
	 * Send only the texts with text ({@see BlockStructureGuard::has_text()}, attribute values in html); the rest come back
	 * unchanged and are not billed.
	 *
	 * @since 1.0.7.5
	 * @param array<int, string> $texts Texts.
	 * @param callable           $send   Translates a list of texts, answers in order.
	 * @param string             $format 'html' or 'text'.
	 * @phpstan-param callable(array<int, string>): array<int, string> $send
	 * @return array<int, string> Parallel to $texts.
	 * @throws \RuntimeException When $send answers a different number of texts.
	 * @throws ItemsFailedException With positions in $texts, when $send names failed texts.
	 */
	protected function without_blank( array $texts, callable $send, string $format = 'html' ): array {
		$texts = array_values( $texts );
		$at    = [];

		foreach ( $texts as $i => $text ) {
			if ( BlockStructureGuard::has_text( (string) $text, 'text' !== $format ) ) {
				$at[] = $i;
			}
		}

		if ( count( $at ) === count( $texts ) ) {
			return $send( $texts );
		}

		if ( [] === $at ) {
			return $texts;
		}

		try {
			$out = array_values( $send( array_map( static fn( int $i ): string => (string) $texts[ $i ], $at ) ) );
		} catch ( ItemsFailedException $e ) {
			throw new ItemsFailedException( $e->failure, $at[ $e->first ] ?? $e->first, $at[ $e->last ] ?? $e->last ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The provider's own exception, escaped where it was thrown.
		}

		// Merged by position: a different count would shift every later answer.
		if ( count( $out ) !== count( $at ) ) {
			throw new \RuntimeException(
				esc_html(
					sprintf(
						/* translators: 1: number of translations returned, 2: number sent */
						__( 'Translation provider returned %1$d entries for a batch of %2$d; aborting to avoid overwriting source text with empty strings.', 'perflocale' ),
						count( $out ),
						count( $at )
					)
				)
			);
		}

		foreach ( $at as $k => $i ) {
			$texts[ $i ] = (string) $out[ $k ];
		}

		return $texts;
	}

	/**
	 * Whether placeholders (block, shortcode, "Do not translate") go as empty elements, for a provider that returns HTML comments as text.
	 *
	 * @since 1.0.7.4
	 * @return bool
	 */
	public function placeholders_as_elements(): bool {
		return false;
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_usage(): int {
		return $this->session_usage;
	}

	/**
	 * Make an HTTP request with retry logic, SSL enforcement, and SSRF protection. Each attempt is counted under the
	 * monthly cap on its whole body ({@see sized_request()}).
	 *
	 * @param string               $url API URL.
	 * @param array<string, mixed> $args Request arguments for wp_remote_request().
	 * @param int                  $retries Number of retries on failure.
	 * @param bool                 $fast_fail Cap retries and timeout.
	 * @return array<string, mixed> Response array with 'code' and 'body'.
	 *
	 * @throws \RuntimeException If all retries fail or URL is blocked.
	 * @throws \PerfLocale\Concurrency\BreakerOpenException When the circuit breaker for this provider is open.
	 * @throws DeadlineReachedException When a call or wait does not fit before a slice's deadline ({@see CallDeadline}).
	 */
	protected function make_request( string $url, array $args, int $retries = 3, bool $fast_fail = false ): array {
		return $this->sized_request( $url, $args, $retries, $fast_fail );
	}

	/**
	 * A text-free request (a connection probe): make_request() without the send gate; any body is refused.
	 *
	 * @param string               $url     API URL.
	 * @param array<string, mixed> $args    Request arguments for wp_remote_request(); no body.
	 * @param int                  $retries Number of retries on failure.
	 * @param bool                 $fast_fail Short timeout, one try.
	 * @return array<string, mixed> Response array with 'code' and 'body'.
	 * @throws \RuntimeException When a body is given or the request fails.
	 */
	protected function poll_request( string $url, array $args, int $retries = 3, bool $fast_fail = false ): array {
		return $this->request( $url, $args, $retries, $fast_fail, false, 0, '' );
	}

	/**
	 * Send as make_request() does, with the size the caller encoded.
	 *
	 * @since 1.0.8.1
	 * @param string               $url       API URL.
	 * @param array<string, mixed> $args      Request arguments for wp_remote_request().
	 * @param int                  $retries   Number of retries on failure.
	 * @param bool                 $fast_fail Cap retries and timeout.
	 * @param int|null             $chars     Characters of billed text this request sends (0 for a poll); null = the
	 *                                        whole body ({@see body_chars()}). Each attempt is counted under the monthly cap.
	 * @param string               $billed    Body key holding the text the provider bills ('' = the whole body): what
	 *                                        request_args adds there is charged, whatever it moved from elsewhere.
	 * @return array<string, mixed> Response array with 'code' and 'body'.
	 *
	 * @throws \RuntimeException If all retries fail, the URL is blocked or the send is withheld.
	 * @throws \PerfLocale\Concurrency\BreakerOpenException When the circuit breaker for this provider is open.
	 * @throws DeadlineReachedException When a call or wait does not fit before a slice's deadline ({@see CallDeadline}).
	 */
	final protected function sized_request( string $url, array $args, int $retries = 3, bool $fast_fail = false, ?int $chars = null, string $billed = '' ): array {
		return $this->request( $url, $args, $retries, $fast_fail, true, $chars, $billed );
	}

	/**
	 * try_request(), and the breaker's probe lease given back when the call ends without a word on the provider's health (a
	 * refused text, a limit, a wait, no time left): the next caller probes at once. The breaker's state stays. After a failed
	 * send the lease stays too and runs out by itself, or every caller would send to a provider that is down.
	 *
	 * @param string               $url       As try_request().
	 * @param array<string, mixed> $args      As try_request().
	 * @param int                  $retries   As try_request().
	 * @param bool                 $fast_fail As try_request().
	 * @param bool                 $asks      As try_request().
	 * @param int|null             $chars     As try_request().
	 * @param string               $billed    As try_request().
	 * @return array<string, mixed>
	 */
	private function request( string $url, array $args, int $retries, bool $fast_fail, bool $asks, ?int $chars, string $billed ): array {
		$passed = '';

		try {
			return $this->try_request( $url, $args, $retries, $fast_fail, $asks, $chars, $billed, $passed );
		} finally {
			// Only a call the breaker let through and whose last send did not fail; an answer not judged yet keeps the lease until
			// accept_response() or reject_response().
			if ( '' !== $passed && '' === $this->pending_success_key ) {
				\PerfLocale\Concurrency\Breaker::record_paced( $passed );
			}
		}
	}

	/**
	 * The attempts of request().
	 *
	 * @param string               $url       API URL.
	 * @param array<string, mixed> $args      Request arguments.
	 * @param int                  $retries   Number of retries on failure.
	 * @param bool                 $fast_fail Short timeout, one try.
	 * @param bool                 $asks      Ask the send gate before each attempt.
	 * @param int|null             $chars     As sized_request().
	 * @param string               $billed    As sized_request().
	 * @param string               $passed    Set to the breaker key once the breaker let the call through; '' again after a
	 *                                        send that failed (no answer, 5xx).
	 * @return array<string, mixed>
	 * @throws \RuntimeException If all retries fail, the URL is blocked or the send is withheld.
	 * @throws \PerfLocale\Concurrency\BreakerOpenException When the circuit breaker for this provider is open.
	 * @throws \PerfLocale\Concurrency\BreakerOpenException When the account has no credit (code 402).
	 * @throws DeadlineReachedException When a call or wait does not fit before a slice's deadline.
	 */
	private function try_request( string $url, array $args, int $retries, bool $fast_fail, bool $asks, ?int $chars, string $billed, string &$passed ): array {
		$before = self::sizes( $args, $billed );
		if ( is_multisite() ) {
			$refusal = MtAddressMark::refusal( $this->settings, $this->get_id(), $this->get_name() );

			if ( '' !== $refusal ) {
				throw new \RuntimeException( esc_html( $refusal ) );
			}
		}

		// SSRF check; for a host name each attempt connects to the address it judged (Helper::remote_request_pinned()).
		// Docs: docs-ai/11-code-rationale.md, "AbstractProvider: request guards".
		$pinned_ip = $this->validate_url( $url );

		if ( '' !== $pinned_ip && self::proxy_refuses( $url ) ) {
			throw new \RuntimeException( 'Machine translation refused: this site sends the provider request through an HTTP proxy, and a filter on this site refuses proxied requests to custom hosts.' );
		}

		// An open breaker throws at once so callers can fall back without burning the retries; `mt_{id}` is the key
		// Site Health shows.
		$breaker_key = $this->breaker_key();

		// Drop a success armed by an earlier call whose caller never confirmed it.
		$this->pending_success_key = '';

		if ( \PerfLocale\Concurrency\Breaker::is_open( $breaker_key ) ) {
			throw self::breaker_open( $breaker_key, $this->get_name() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped there.
		}

		$passed = $breaker_key;

		if ( $fast_fail ) {
			$retries         = 1;
			$args['timeout'] = min( (int) ( $args['timeout'] ?? 30 ), 8 );
		}

		// SSL verification on.
		if ( ! isset( $args['sslverify'] ) ) {
			$args['sslverify'] = true;
		}

		// No redirects: a validated public host could redirect into an internal one. Not reject_unsafe_urls (it refuses
		// ports like a self-hosted LibreTranslate's :5000). The pinned request keeps 0 whatever request_args returns.
		$args['redirection'] = 0;

		// Cap the buffered response body at 8 x the payload + 16 KB (at least 64 KB): a runaway reply would be a fatal.
		// Over the cap the body is cut silently and fails as a JSON parse error; set only when absent.
		if ( ! isset( $args['limit_response_size'] ) ) {
			$payload = $args['body'] ?? '';

			if ( is_array( $payload ) ) {
				$encoded = wp_json_encode( $payload );
				$payload = is_string( $encoded ) ? $encoded : '';
			}

			$payload_bytes = is_string( $payload ) ? strlen( $payload ) : 0;

			$args['limit_response_size'] = max( 65536, ( 8 * $payload_bytes ) + 16384 );
		}

		/**
		 * Filter the wp_remote_request() arguments sent to a machine-translation provider (proxies, longer timeouts,
		 * tracing headers). sslverify stays on unless set to false. Since 1.0.8.1 what it adds to the body, or moves into
		 * the text the provider bills, counts toward the monthly character limit; removing body text does not lower the count.
		 * It counts toward the approved total of a Content ReSync run too. Redirects cannot be enabled: `redirection` is always sent as 0.
		 *
		 * @hook perflocale/mt/request_args
		 *
		 * @param array $args wp_remote_request() argument array.
		 * @param string $url Destination URL (already SSRF-validated).
		 * @param string $provider_id Provider slug (e.g. 'deepl', 'google').
		 */
		$args = (array) apply_filters( 'perflocale/mt/request_args', $args, $url, $this->get_id() );

		// A text-free request is not asked: judged after the filter, which may add a body.
		$body = $args['body'] ?? null;

		if ( ! $asks && null !== $body && '' !== $body && [] !== $body ) {
			throw new \RuntimeException( esc_html__( 'Machine translation refused: a text-free request carried a body.', 'perflocale' ) );
		}

		// What the filter added to the body or moved into the billed text is charged too; what it removed is not taken off.
		$after   = self::sizes( $args, $billed );
		$sending = max( 0, $chars ?? $before[0] ) + max( 0, $after[0] - $before[0], $after[1] - $before[1] );
		// WordPress's default when nothing sets one.
		$requested = is_numeric( $args['timeout'] ?? null ) ? (float) $args['timeout'] : 5.0;
		$started   = microtime( true );

		$last_error     = null;
		$failure_reason = '';

		$last_code      = 0;

		// Characters of an admitted attempt proven never sent, which a retry on the same counter row (month) reuses
		// instead of a second admission.
		$credit     = 0;
		$credit_row = '';

		// This provider's characters per minute (0: off); a poll sends no text and is not paced.
		$pace_raw = $sending > 0 ? $this->settings->get( $this->pace_key(), 0 ) : 0;
		$pace     = 0;

		if ( is_numeric( $pace_raw ) && (float) $pace_raw >= 1 ) {
			self::pace_class();
			$pace = ProviderPace::value( $pace_raw );
		}

		for ( $attempt = 1; $attempt <= $retries; $attempt++ ) {
			// A retry judges the host again (after a transport error the cached DNS answers are dropped below).
			if ( $attempt > 1 ) {
				$pinned_ip = $this->validate_url( $url );
			}

			// Every attempt asks the send gate, text or not (a text-free call is poll_request()). A refusal ends the call here.
			if ( $asks ) {
				SendGate::ask( $this->get_id() );
			}
			// A pacing wait does not count toward the call's window. After a wait the gate is asked again: the post may
			// have been withheld meanwhile (the gate reads its row, past every cache).
			if ( $pace > 0 ) {
				$slept    = $this->pace( $sending, $pace, $fast_fail );
				$started += $slept;

				if ( $asks && $slept > 0 ) {
					SendGate::ask( $this->get_id() );
				}
			}

			// Clamped after the filter, so no filtered timeout outlasts a slice or an interactive request.
			$call_args = $args;
			$timeout   = CallDeadline::timeout( $requested );

			if ( $timeout < $requested ) {
				$call_args['timeout'] = $timeout;
			}

			// Every attempt is counted under the monthly cap just before it goes out, after every refusal above.
			if ( $sending > 0 && ( $credit < $sending || MtBudget::of( $this->settings, $this->get_id() )->row() !== $credit_row ) ) {
				$this->admit( $sending );
			}

			// Only an admitted send goes into the pacing minute: a refusal above sends nothing.
			if ( $pace > 0 ) {
				ProviderPace::sent( $this->get_id(), $sending, microtime( true ) );
			}

			$credit   = 0;
			$response = Helper::remote_request_pinned( $url, $call_args, $pinned_ip );

			if ( is_wp_error( $response ) ) {
				$passed    = '';
				$raw       = $response->get_error_message();
				$timed_out = 1 === preg_match( '/cURL error 28\b|timed out/i', $raw );

				// Only a failure to reach the host proves nothing was sent (resolve, connect, TLS handshake); any other
				// transport error may have been received and billed.
				if ( 1 === preg_match( '/cURL error (6|7|35|51|58|60)\b/', $raw ) ) {
					$credit     = $sending;
					$credit_row = $this->admitted_row;
				}

				// Cut by an interactive request's clamp: the post goes to a job (or fails named), the provider is not at fault.
				if ( $timed_out && $timeout < $requested && null === CallDeadline::window() ) {
					throw new DeadlineReachedException();
				}

				// Raw transport text can carry the request URL or headers: only its cURL error number is kept.
				$last_error     = self::transport_error( $raw, $timed_out ? $timeout : 0.0 );
				$last_code      = $timed_out ? 504 : 0;
				$failure_reason = 'transient';
				$this->log_error( 1 === preg_match( '/cURL error (\d+)/', $raw, $m ) ? 'transport error (cURL error ' . (int) $m[1] . ')' : 'transport error', $failure_reason );

				// The host may have moved: drop its cached DNS answers.
				if ( '' !== $pinned_ip ) {
					self::forget_dns( $url );
				}

				if ( $attempt < $retries ) {
					// Exponential backoff: 1s, 2s, 4s.
					$backoff = (int) pow( 2, $attempt - 1 );

					if ( CallDeadline::wait( $backoff ) ) {
						continue;
					}

					self::stop_unless_slow( max( $timeout, microtime( true ) - $started ), $backoff );
				}

				break;
			}

			$code      = (int) wp_remote_retrieve_response_code( $response );
			$last_code = $code;
			$passed    = $code >= 500 ? '' : $breaker_key;

			// No credit: no retry and no wait; the breaker opens as for a refused key.
			if ( self::no_credit( $code, wp_remote_retrieve_body( $response ) ) ) {
				$this->log_error( 'HTTP ' . $code, 'quota' );
				\PerfLocale\Concurrency\Breaker::record_failure( $breaker_key, 'quota', 1 );

				throw self::no_credit_error( $breaker_key, $this->get_name() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped there.
			}

			// DeepL's own status for a plan whose characters are used up: the same stop with its own text.
			if ( 456 === $code && 'deepl' === $this->get_id() ) {
				$this->log_error( 'HTTP 456', 'quota' );
				\PerfLocale\Concurrency\Breaker::record_failure( $breaker_key, 'quota_used', 1 );

				throw self::quota_used_error( $breaker_key, $this->get_name() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped there.
			}

			// 429 or 503 with a usable Retry-After: slept when it fits (at most 60 s), else a paced stop at the provider's
			// time, never a failure of the item and never a breaker record (a provider pacing us is working).
			if ( 429 === $code || 503 === $code ) {
				$retry_after = self::retry_after( wp_remote_retrieve_header( $response, 'retry-after' ), wp_remote_retrieve_header( $response, 'date' ) );

				if ( null !== $retry_after && $retry_after >= 1 ) {
					$wait = min( max( $retry_after, (int) pow( 2, 429 === $code ? $attempt : $attempt - 1 ) ), self::retry_after_max() );

					if ( CallDeadline::pause( $wait, $attempt < $retries && ! $fast_fail ) ) {
						// A provider's wait does not count toward the call's window.
						$started       += $wait;
						$failure_reason = 'rate_limit';
						continue;
					}

					\PerfLocale\Concurrency\Breaker::record_paced( $breaker_key );

					throw new DeadlineReachedException( time() + $wait, true, '', $retry_after ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Ints; the message is escaped in the class.
				}
			}

			// 429 without a usable Retry-After: today's backoff, counted on the breaker when it cannot be slept.
			if ( 429 === $code && $attempt < $retries ) {
				$wait = self::backoff( $attempt );

				if ( ! CallDeadline::wait( $wait ) ) {
					$job_wait = CallDeadline::resumable() ? $this->rate_wait( $breaker_key, $wait ) : null;

					if ( null !== $job_wait ) {
						throw $job_wait;
					}

					\PerfLocale\Concurrency\Breaker::record_failure( $breaker_key, 'rate_limit' );

					throw new DeadlineReachedException( time() + $wait, true, '', 0 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Ints; the message is escaped in the class.
				}

				$started       += $wait;
				$failure_reason = 'rate_limit';
				continue;
			}

			if ( $code >= 200 && $code < 300 ) {
				// 200 is not yet success: an unusable body must count as a failure, so parse_json_response() settles it.
				// Docs: docs-ai/11-code-rationale.md, "AbstractProvider: breaker accounting".
				$this->pending_success_key = $breaker_key;

				// An answer ends a job's run of 429s.
				if ( CallDeadline::resumable() ) {
					self::pace_class();
					ProviderPace::answered( $this->get_id(), microtime( true ) );
				}

				$body = wp_remote_retrieve_body( $response );

				return [
					'code' => $code,
					'body' => $body,
				];
			}

			// The body goes nowhere: a hostile endpoint can echo the sent text or secrets no mask knows.
			$last_error = self::http_error( (int) $code );

			// 401/403 trips the breaker on the first hit (retries cannot fix a bad key); 429 and 5xx use the sliding window.
			if ( $code === 401 || $code === 403 ) {
				$failure_reason = 'auth';
			} elseif ( $code === 429 ) {
				$failure_reason = 'rate_limit';
			} elseif ( $code >= 500 ) {
				$failure_reason = 'transient';
			} else {
				$failure_reason = 'http_' . $code;
			}

			$this->log_error( 'HTTP ' . (int) $code, $failure_reason );

			if ( $code >= 400 && $code < 500 && $code !== 429 ) {
				// Client error: no retry.
				break;
			}

			// 5xx: back off 1 s, 2 s like a transport error instead of hammering an overloaded endpoint.
			if ( $code >= 500 && $attempt < $retries ) {
				$backoff = (int) pow( 2, $attempt - 1 );

				if ( ! CallDeadline::wait( $backoff ) ) {
					self::stop_unless_slow( max( $timeout, microtime( true ) - $started ), $backoff );
					break;
				}
			}
		}

		// A job that the provider still refuses with 429 (no usable Retry-After) waits and sends the item again.
		$job_wait = 429 === $last_code && 'rate_limit' === $failure_reason && CallDeadline::resumable() ? $this->rate_wait( $breaker_key, 0 ) : null;

		if ( null !== $job_wait ) {
			throw $job_wait;
		}

		// Only provider-health failures count toward the breaker (auth, rate_limit, transient); a per-request 4xx such as
		// an unsupported language pair does not, or one bad batch would take the provider offline.
		if ( in_array( $failure_reason, [ 'auth', 'rate_limit', 'transient' ], true ) ) {
			$threshold_override = $failure_reason === 'auth' ? 1 : 0;
			\PerfLocale\Concurrency\Breaker::record_failure( $breaker_key, $failure_reason, $threshold_override );
		}

		throw new \RuntimeException(
			esc_html(
				sprintf(
					/* translators: 1: Provider name, 2: failure category, 3: Error message */
					__( 'Translation API error (%1$s) [%2$s]: %3$s', 'perflocale' ),
					$this->get_name(),
					$failure_reason !== '' ? $failure_reason : 'unknown',
					$last_error ?? __( 'Unknown error', 'perflocale' )
				)
			),
			$last_code, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- An int: the provider's HTTP status (504: timed out), read by REST callers.
			429 === $last_code ? self::own_wait( $retries, $breaker_key ) : null // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The previous exception is not output.
		);
	}

	/**
	 * Load ProviderPace: a cold class outside the classmap (owner 10-31), used only when pacing or after a 429 in a job.
	 *
	 * @return void
	 */
	private static function pace_class(): void {
		require_once __DIR__ . '/ProviderPace.php';
	}

	/**
	 * This provider's characters-per-minute setting key (owner L-7868: one value per provider).
	 *
	 * @since 1.0.8.1
	 * @return string
	 */
	protected function pace_key(): string {
		return 'mt_' . $this->get_id() . '_chars_per_minute';
	}

	/**
	 * Wait for the site's characters per minute before a send: slept when it fits, a paced stop in a job that
	 * continues one, else sent at once (an interactive request never waits). The caller records the send once admitted.
	 *
	 * @param int  $chars     Characters of this send.
	 * @param int  $limit     Characters per minute.
	 * @param bool $fast_fail A quick call: never slept.
	 * @return int Seconds slept.
	 * @throws DeadlineReachedException A pacing stop, before anything is sent.
	 */
	private function pace( int $chars, int $limit, bool $fast_fail ): int {
		self::pace_class();

		$id    = $this->get_id();
		$wait  = (int) ceil( ProviderPace::wait( $id, $chars, $limit, microtime( true ) ) );
		$slept = 0;

		if ( $wait > 0 && ProviderPace::waits() ) {
			$cli = CallDeadline::$cli ?? 'cli' === PHP_SAPI;
			$max = $cli || null !== CallDeadline::room() ? PHP_INT_MAX : CallDeadline::WEB_SLEEP_MAX;

			if ( ! $fast_fail && $wait <= $max && CallDeadline::wait( $wait ) ) {
				$slept = $wait;
			} elseif ( CallDeadline::resumable() ) {
				throw new DeadlineReachedException( time() + $wait, true, '', null, true ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Ints; the message is escaped in the class.
			}
		}

		return $slept;
	}

	/**
	 * A job's wait after a 429 without a usable Retry-After, growing with each one in a row; null once
	 * ProviderPace::MAX_STRIKES came (the caller then fails it as before, counted on the breaker).
	 *
	 * @param string $breaker_key Breaker key.
	 * @param int    $least       Shortest wait in seconds.
	 * @return DeadlineReachedException|null
	 */
	private function rate_wait( string $breaker_key, int $least ): ?DeadlineReachedException {
		self::pace_class();

		$wait = ProviderPace::strike( $this->get_id(), self::retry_after_max(), microtime( true ) );

		if ( null === $wait ) {
			return null;
		}

		\PerfLocale\Concurrency\Breaker::record_paced( $breaker_key );

		return new DeadlineReachedException( time() + max( $least, $wait ), true, '', 0 );
	}

	/**
	 * The REST status for a machine translation failure: the provider's refusal of the item as its own 4xx (400, 413,
	 * 422), a provider wait as 429, a timeout as 504, any other provider failure (no credit too) as 502; a send refused on an unread size
	 * or usage, or by an open breaker, as 503 (busy, try again); 500 for the site's own.
	 *
	 * @since 1.0.8
	 * @param \Throwable $e The failure.
	 * @return int
	 */
	public static function rest_status( \Throwable $e ): int {
		if ( $e instanceof DeadlineReachedException && $e->paced() ) {
			return 429;
		}

		$code = $e->getCode();

		return match ( true ) {
			$e instanceof \PerfLocale\Concurrency\BreakerOpenException => in_array( $code, [ 402, 456, self::NO_PROVIDER ], true ) ? 502 : 503,
			! is_int( $code ) || $e instanceof NotSavedException => 500,
			$e instanceof NotSentException && NotSentException::UNREAD === $code => 503,
			in_array( $code, [ 400, 413, 422, 429, 504 ], true ) => $code,
			$code >= 400 && $code < 600 => 502,
			default => 500,
		};
	}

	/**
	 * Seconds a REST 429, or an open breaker's 503, asks the caller to wait (Retry-After): the wait the failure carries (a
	 * paced stop, a hand-off that could not queue, own_wait(), the breaker's cooldown left), else the backoff after one try.
	 *
	 * @since 1.0.8.1
	 * @param \Throwable $e A failure rest_status() maps to 429, or an open breaker.
	 * @return int At least 1.
	 */
	public static function rest_wait( \Throwable $e ): int {
		if ( $e instanceof \PerfLocale\Concurrency\BreakerOpenException ) {
			return max( 1, \PerfLocale\Util\Scalar::int( \PerfLocale\Concurrency\Breaker::status( $e->get_breaker_key() )['cooldown_remaining'] ?? 0 ) );
		}

		for ( $depth = 0; null !== $e && $depth < 8; $depth++, $e = $e->getPrevious() ) {
			if ( $e instanceof DeadlineReachedException && $e->paced() ) {
				return $e->wait();
			}

			if ( $e instanceof PiecesHandOff && 'wait' === $e->reason ) {
				return max( 1, $e->wait );
			}
		}

		return self::backoff( 1 );
	}

	/**
	 * PerfLocale's wait before its next send after a 429 without a usable Retry-After, as the paced stop rest_wait()
	 * reads: the backoff after $tries tries, or the breaker's cool-down while the failure left it open.
	 *
	 * @param int    $tries       Tries made.
	 * @param string $breaker_key Breaker key.
	 * @return DeadlineReachedException
	 */
	protected static function own_wait( int $tries, string $breaker_key ): DeadlineReachedException {
		$breaker = \PerfLocale\Concurrency\Breaker::status( $breaker_key );
		$wait    = self::backoff( $tries );

		if ( 'open' === ( $breaker['state'] ?? null ) && is_int( $breaker['cooldown_remaining'] ?? null ) ) {
			$wait = max( $wait, $breaker['cooldown_remaining'] );
		}

		return new DeadlineReachedException( time() + $wait, true, '', 0 );
	}

	/**
	 * Backoff after $tries 429s without a usable Retry-After, in seconds.
	 *
	 * @param int $tries Tries made.
	 * @return int
	 */
	private static function backoff( int $tries ): int {
		return min( (int) pow( 2, $tries ), self::retry_after_max() );
	}

	/**
	 * The longest wait a provider's Retry-After is honoured for, in seconds (a job continues then).
	 *
	 * @return int 1 to 3600.
	 */
	protected static function retry_after_max(): int {
		/**
		 * Filter the longest provider wait (Retry-After) honoured, in seconds: a background job continues after it. At
		 * most 60 s are slept inside one request; a longer wait stops the job until then or hands the post to a job.
		 * A value that is not a number of seconds above 0 keeps the default.
		 *
		 * @hook perflocale/mt/retry_after_max_seconds
		 * @param float $max_seconds Default 300; clamped to 1-3600.
		 */
		return self::clamp_wait( \PerfLocale\Util\FilterCount::clamp_seconds( apply_filters( 'perflocale/mt/retry_after_max_seconds', 300.0 ), 300.0, false ) );
	}

	/**
	 * A filtered longest wait clamped to 1-3600 s; 300 for anything not a finite number.
	 *
	 * @param mixed $max Filter result.
	 * @return int
	 */
	private static function clamp_wait( mixed $max ): int {
		return is_numeric( $max ) && is_finite( (float) $max ) ? (int) max( 1, min( 3600, (float) $max ) ) : 300;
	}

	/**
	 * Whether a breaker is open because the account has no credit or its quota is used up; false once its cooldown passed (a send may try again).
	 *
	 * @since 1.0.8.3
	 * @param string $breaker_key Breaker key.
	 * @return bool
	 */
	public static function out_of_credit( string $breaker_key ): bool {
		$status = \PerfLocale\Concurrency\Breaker::status( $breaker_key );

		return in_array( $status['reason'] ?? '', [ 'quota', 'quota_used' ], true ) && 'open' === ( $status['state'] ?? '' ) && \PerfLocale\Util\Scalar::int( $status['cooldown_remaining'] ?? 0 ) > 0;
	}

	/**
	 * Why a failed send stops every later one: 'quota' (no credit, or the quota used up), 'auth' (refused key),
	 * 'no_provider' (the WordPress AI Client has no provider), else ''.
	 *
	 * @since 1.0.8.3
	 * @param \Throwable $e What the send threw.
	 * @return string
	 */
	public static function stop_reason( \Throwable $e ): string {
		return match ( true ) {
			$e instanceof NotSavedException => '',
			402 === $e->getCode() => 'quota',
			self::NO_PROVIDER === $e->getCode() => 'no_provider',
			$e instanceof \PerfLocale\Concurrency\BreakerOpenException => match ( true ) {
				456 === $e->getCode() => 'quota',
				self::out_of_credit( $e->get_breaker_key() ) => 'quota',
				'auth' === ( \PerfLocale\Concurrency\Breaker::status( $e->get_breaker_key() )['reason'] ?? '' ) => 'auth',
				default => '',
			},
			in_array( $e->getCode(), [ 401, 403 ], true ) => 'auth',
			default => '',
		};
	}

	/**
	 * Key of the breaker that pauses this provider's sends.
	 *
	 * @since 1.0.8.3
	 * @return string
	 */
	public function breaker_key(): string {
		return 'mt_' . $this->get_id();
	}

	/**
	 * Name of the account a send is billed to, for a no-credit text.
	 *
	 * @since 1.0.8.3
	 * @return string
	 */
	public function account_label(): string {
		return $this->get_name();
	}

	/**
	 * Whether an answer says the account has no credit: HTTP 402, or a 429 whose error code or type says so.
	 *
	 * @param int   $code HTTP status.
	 * @param mixed $body Response body.
	 * @return bool
	 */
	protected static function no_credit( int $code, mixed $body ): bool {
		if ( 402 === $code ) {
			return true;
		}

		$json  = 429 === $code && is_string( $body ) ? json_decode( $body, true, 16 ) : null;
		$error = is_array( $json ) && is_array( $json['error'] ?? null ) ? $json['error'] : [];

		return in_array( $error['code'] ?? null, self::NO_CREDIT, true ) || in_array( $error['type'] ?? null, self::NO_CREDIT, true );
	}

	/**
	 * The failure of a send the provider refused for want of credit, code 402.
	 *
	 * @param string $breaker_key Breaker key (a sanitized slug).
	 * @param string $name        Provider name.
	 * @return \PerfLocale\Concurrency\BreakerOpenException
	 */
	protected static function no_credit_error( string $breaker_key, string $name ): \PerfLocale\Concurrency\BreakerOpenException {
		/* translators: %s: provider name, such as OpenAI */
		$text = sprintf( __( 'The %s account has no credit left. Add credit or check billing with the provider, then try again.', 'perflocale' ), $name );

		return new \PerfLocale\Concurrency\BreakerOpenException( $breaker_key, esc_html( $text ), null, 402 );
	}

	/**
	 * The failure of a send while the account's quota for the period is used up, code 456.
	 *
	 * @param string $breaker_key Breaker key (a sanitized slug).
	 * @param string $name        Provider name.
	 * @return \PerfLocale\Concurrency\BreakerOpenException
	 */
	private static function quota_used_error( string $breaker_key, string $name ): \PerfLocale\Concurrency\BreakerOpenException {
		/* translators: %s: provider name, such as DeepL */
		$text = sprintf( __( 'The %s quota for this period is used up, so nothing was sent. Change the plan with the provider or wait for the next period, then try again.', 'perflocale' ), $name );

		return new \PerfLocale\Concurrency\BreakerOpenException( $breaker_key, esc_html( $text ), null, 456 );
	}

	/**
	 * What to do when the WordPress AI Client has no provider.
	 *
	 * @since 1.0.8.3
	 * @return string
	 */
	public static function no_provider_text(): string {
		return __( 'No AI provider is connected. Connect one under Settings → Connectors.', 'perflocale' );
	}

	/**
	 * The refusal of a call while the breaker is open: no credit (code 402), quota used up (456), else unreachable.
	 *
	 * @since 1.0.8.3
	 * @param string $breaker_key Breaker key (a sanitized slug).
	 * @param string $name        Provider name.
	 * @return \PerfLocale\Concurrency\BreakerOpenException
	 */
	public static function breaker_open( string $breaker_key, string $name ): \PerfLocale\Concurrency\BreakerOpenException {
		$status = \PerfLocale\Concurrency\Breaker::status( $breaker_key );
		$wait   = \PerfLocale\Util\Scalar::int( $status['cooldown_remaining'] ?? 0 );

		if ( self::out_of_credit( $breaker_key ) ) {
			if ( 'quota_used' === $status['reason'] ) {
				return self::quota_used_error( $breaker_key, $name );
			}

			$wait = max( 1, $wait );
			/* translators: 1: provider name, such as OpenAI, 2: seconds until the provider is tried again */
			$text = sprintf( _n( 'The %1$s account has no credit left, so nothing was sent. Add credit or check billing with the provider, then try again in %2$d second.', 'The %1$s account has no credit left, so nothing was sent. Add credit or check billing with the provider, then try again in %2$d seconds.', $wait, 'perflocale' ), $name, $wait );

			return new \PerfLocale\Concurrency\BreakerOpenException( $breaker_key, esc_html( $text ), null, 402 );
		}

		/* translators: 1: Provider name, 2: seconds until probe */
		$text = sprintf( __( 'Translation provider %1$s is temporarily unreachable (circuit breaker open; retry in %2$ds).', 'perflocale' ), $name, $wait );

		return new \PerfLocale\Concurrency\BreakerOpenException( $breaker_key, esc_html( $text ) );
	}

	/**
	 * Why a job stopped at an account without credit or with its quota used up, and the next step.
	 *
	 * @since 1.0.8.3
	 * @param \Throwable $e A failure whose stop_reason() is 'quota'.
	 * @return string
	 */
	public static function no_credit_stop( \Throwable $e ): string {
		if ( 456 === $e->getCode() ) {
			return __( 'The provider quota for this period is used up, so the job was stopped. Change the plan with the provider or wait for the next period, then retry the job.', 'perflocale' );
		}

		return __( 'The provider account has no credit left, so the job was stopped. Add credit or check billing with the provider, then retry the job.', 'perflocale' );
	}

	/**
	 * The shown text of a provider's HTTP error: its status and a fixed hint.
	 *
	 * @param int $code HTTP status.
	 * @return string
	 */
	private static function http_error( int $code ): string {
		$hint = match ( true ) {
			401 === $code || 403 === $code => __( 'The provider refused the key or access: check the key under PerfLocale → Settings.', 'perflocale' ),
			429 === $code => __( 'The provider is limiting requests: try again later.', 'perflocale' ),
			413 === $code => __( 'The request is larger than the provider accepts.', 'perflocale' ),
			$code >= 500 => __( 'The provider had a server error: try again later.', 'perflocale' ),
			default => __( 'The provider refused this request.', 'perflocale' ),
		};

		/* translators: 1: HTTP status, 2: what happened and what to do */
		return sprintf( __( 'HTTP %1$d. %2$s', 'perflocale' ), $code, $hint );
	}

	/**
	 * The shown text of a transport error: a timeout with its seconds, else its cURL error number, if any, and a hint.
	 *
	 * @param string $raw     Transport error message.
	 * @param float  $seconds The call's timeout when it timed out; 0 otherwise.
	 * @return string
	 */
	private static function transport_error( string $raw, float $seconds = 0.0 ): string {
		if ( $seconds > 0 ) {
			return self::timeout_error( $seconds );
		}

		if ( 1 === preg_match( '/cURL error (\d+)/', $raw, $m ) ) {
			/* translators: %d: cURL error number */
			return sprintf( __( 'Could not reach the provider (cURL error %d). Check the network or try again later.', 'perflocale' ), (int) $m[1] );
		}

		return __( 'Could not reach the provider. Check the network or try again later.', 'perflocale' );
	}

	/**
	 * The shown text of a call that timed out: the cause, its seconds and the next step.
	 *
	 * @param float $seconds The call's timeout.
	 * @return string
	 */
	public static function timeout_error( float $seconds ): string {
		$seconds = (int) max( 1, round( $seconds ) );

		return sprintf(
			/* translators: %d: seconds */
			_n( 'The provider did not answer within %d second (the request timed out). Try again later; a slow provider needs a longer timeout (perflocale/mt/request_args) or smaller parts (perflocale/mt/piece_chars).', 'The provider did not answer within %d seconds (the request timed out). Try again later; a slow provider needs a longer timeout (perflocale/mt/request_args) or smaller parts (perflocale/mt/piece_chars).', $seconds, 'perflocale' ),
			$seconds
		);
	}

	/**
	 * A failed call to the PHP error log, only with WP_DEBUG_LOG on: its status and category, never the provider's text.
	 *
	 * @since 1.0.7.5
	 * @param string $what     What failed, such as "HTTP 400".
	 * @param string $category Failure category, such as "auth".
	 * @return void
	 */
	protected function log_error( string $what, string $category ): void {
		if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Opt-in diagnosis (WP_DEBUG_LOG).
			error_log( sprintf( '[PerfLocale] %s %s: %s', $this->get_name(), $what, $category ) );
		}
	}

	/**
	 * No time left for a retry: stop the slice so the next one retries, unless this call (all attempts) had a long
	 * window and failed on its own; then it fails, so a slow provider cannot loop.
	 *
	 * @param float $timeout Seconds this call had: its attempts so far, or the failed attempt's timeout.
	 * @param int   $backoff Wait before the next attempt.
	 * @return void
	 * @throws DeadlineReachedException When the window was short.
	 */
	private static function stop_unless_slow( float $timeout, int $backoff ): void {
		if ( $timeout < CallDeadline::SLOW_CALL_SECONDS ) {
			throw new DeadlineReachedException( time() + $backoff ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- An int; the message is escaped in the class.
		}
	}

	/**
	 * Decode a JSON body (a list for Microsoft, an object for DeepL and Google) and settle the armed success.
	 *
	 * @param string $body Raw response body.
	 * @return array<int|string, mixed> Decoded JSON data.
	 *
	 * @throws \RuntimeException If JSON is invalid.
	 */
	protected function parse_json_response( string $body ): array {
		$data = $this->decode_json_response( $body );

		$this->accept_response();

		return $data;
	}

	/**
	 * Decode a JSON body; a body that is not JSON counts as a failure. The caller settles success once the content is
	 * usable ({@see accept_response()}, {@see reject_response()}).
	 *
	 * @since 1.0.7.5
	 * @param string $body Raw response body.
	 * @return array<int|string, mixed> Decoded JSON data.
	 * @throws \RuntimeException If JSON is invalid.
	 */
	protected function decode_json_response( string $body ): array {
		$data = json_decode( $body, true );

		if ( json_last_error() !== JSON_ERROR_NONE ) {
			$this->reject_response( 'malformed' );

			throw new \RuntimeException(
				esc_html(
					sprintf(
						'Invalid JSON response from %s: %s',
						$this->get_name(),
						json_last_error_msg()
					)
				)
			);
		}

		if ( ! is_array( $data ) ) {
			$this->reject_response( 'malformed' );

			throw new \RuntimeException(
				esc_html( sprintf( 'Unexpected response format from %s.', $this->get_name() ) )
			);
		}

		return $data;
	}

	/**
	 * Confirm the last 2xx body was usable, for a provider that reads make_request()'s body without
	 * parse_json_response(); otherwise an old failure streak lingers.
	 *
	 * @return void
	 */
	protected function accept_response(): void {
		if ( $this->pending_success_key === '' ) {
			return;
		}

		$key                       = $this->pending_success_key;
		$this->pending_success_key = '';

		\PerfLocale\Concurrency\Breaker::record_success( $key );
	}

	/**
	 * Whether every entry of an answer list is an array whose $key is a string.
	 *
	 * @since 1.0.7.5
	 * @param array<int|string, mixed> $entries Answer entries.
	 * @param string                   $key     Text key.
	 * @return bool
	 */
	protected static function all_text( array $entries, string $key ): bool {
		foreach ( $entries as $entry ) {
			if ( null === self::text_at( $entry, $key ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The string at a key path of a decoded answer; null when a step is missing or the value is not a string.
	 *
	 * @since 1.0.7.5
	 * @param mixed      $data    Decoded answer.
	 * @param int|string ...$path Keys, outermost first.
	 * @return string|null
	 */
	protected static function text_at( mixed $data, int|string ...$path ): ?string {
		foreach ( $path as $key ) {
			if ( ! is_array( $data ) || ! array_key_exists( $key, $data ) ) {
				return null;
			}

			$data = $data[ $key ];
		}

		return is_string( $data ) ? $data : null;
	}

	/**
	 * Count the last 2xx answer as a breaker failure and throw: its content broke the provider's contract.
	 *
	 * @since 1.0.7.5
	 * @param string $message Escaped message.
	 * @return never
	 * @throws \RuntimeException Always.
	 */
	protected function refuse_response( string $message ): never {
		$this->reject_response( 'malformed' );

		throw new \RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the caller.
	}

	/**
	 * Report a 2xx body that could not be used; counts toward the breaker like a transport failure.
	 *
	 * @param string $reason Short failure tag stored for Site Health.
	 * @return void
	 */
	protected function reject_response( string $reason = 'malformed' ): void {
		$key                       = $this->pending_success_key !== '' ? $this->pending_success_key : $this->breaker_key();
		$this->pending_success_key = '';

		\PerfLocale\Concurrency\Breaker::record_failure( $key, $reason );
	}

	/**
	 * Refuse a URL that targets localhost, a private range or a cloud metadata address.
	 *
	 * @param string $url      URL to validate.
	 * @param bool   $resolved Whether the URL holds an address a host name resolved to.
	 * @return string For a host name, the IPv4 address it resolved to and that
	 *   was judged here (the request is pinned to it); '' for a host on
	 *   perflocale/mt/trusted_hosts and for an IP literal.
	 *
	 * @throws \RuntimeException If URL targets an internal network.
	 */
	private function validate_url( string $url, bool $resolved = false ): string {
		$parsed = wp_parse_url( $url );
		$host   = $parsed['host'] ?? '';

		if ( $host === '' ) {
			throw new \RuntimeException( 'Invalid provider URL: missing host.' );
		}

		$host_lc = strtolower( $host );

		$trusted = \PerfLocale\Util\OutboundUrl::mt_trusted_hosts();

		// Loopback only as the URL's own listed host, never as an address another name resolves to.
		if ( in_array( $host_lc, [ 'localhost', '127.0.0.1', '0.0.0.0', '::1', '[::1]' ], true ) && ( $resolved || ! in_array( $host_lc, $trusted, true ) ) ) {
			throw new \RuntimeException( 'Provider URL cannot target localhost.' );
		}

		if ( in_array( $host_lc, $trusted, true ) ) {
			return '';
		}

		// wp_parse_url() keeps IPv6 hosts in brackets; filter_var() and inet_pton() want the bare literal.
		$host_ip = ( strlen( $host ) >= 2 && $host[0] === '[' && $host[-1] === ']' )
			? substr( $host, 1, -1 )
			: $host;

		// Judge an IPv4-mapped IPv6 address as the IPv4 it carries (both spellings get the same rule), as
		// Webhook\Delivery::is_url_safe() does; keep them in sync.
		if ( Helper::is_ipv6( $host_ip ) ) {
			$host_bin = inet_pton( $host_ip );

			if ( false !== $host_bin && 16 === strlen( $host_bin ) && "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff" === substr( $host_bin, 0, 12 ) ) {
				$unwrapped = inet_ntop( substr( $host_bin, 12 ) );

				if ( false !== $unwrapped ) {
					$host_ip = $unwrapped;
				}
			}
		}

		// An IP literal needs no DNS.
		if ( Helper::is_ip( $host_ip ) ) {
			// Both families; the fc00::/7 and fe80::/10 checks below are a second layer.
			if ( ! Helper::is_public_outbound_address( $host_ip ) ) {
				throw new \RuntimeException( 'Provider URL targets a private or reserved IP address. To use a provider on an internal network, add its host to the perflocale/mt/trusted_hosts filter.' );
			}

			// Unique-local fc00::/7 and link-local fe80::/10, again as a second layer (as Webhook\Delivery::is_url_safe()).
			if ( Helper::is_ipv6( $host_ip ) ) {
				$bin = inet_pton( $host_ip );

				if ( $bin !== false && strlen( $bin ) === 16 ) {
					$first  = ord( $bin[0] );
					$second = ord( $bin[1] );

					// fc00::/7: first 7 bits 1111110.
					if ( ( $first & 0xFE ) === 0xFC ) {
						throw new \RuntimeException( 'Provider URL targets an IPv6 unique-local address.' );
					}

					// fe80::/10: first 10 bits 1111111010.
					if ( $first === 0xFE && ( $second & 0xC0 ) === 0x80 ) {
						throw new \RuntimeException( 'Provider URL targets an IPv6 link-local address.' );
					}
				}
			}

			return '';
		}

		// DNS answers cached for 5 minutes: gethostbyname() has no timeout and a broken resolver blocks for long.
		$cache_key = 'perflocale_dns_' . \PerfLocale\Cache\CacheManager::flush_scoped_hash( $host );
		$ip        = get_transient( $cache_key );

		if ( $ip === false ) {
			$ip = gethostbyname( $host );
			set_transient( $cache_key, $ip, 5 * MINUTE_IN_SECONDS );
		}

		// Fail closed (as Webhook\Delivery::is_url_safe()): gethostbyname() returns its input on failure and does not
		// canonicalise hex or octal literals, so a real public address is required.
		if ( ! is_string( $ip ) || $ip === $host || ! Helper::is_ip( $ip ) ) {
			throw new \RuntimeException( 'Provider URL could not be resolved to a verifiable public IP.' );
		}

		if ( ! Helper::is_public_outbound_address( $ip ) ) {
			throw new \RuntimeException( 'Provider URL resolves to a private or reserved IP address. To use a provider on an internal network, add its host to the perflocale/mt/trusted_hosts filter.' );
		}

		// Loopback 127.0.0.0/8, a second layer as in Webhook\Delivery::is_url_safe().
		if ( str_starts_with( $ip, '127.' ) ) {
			throw new \RuntimeException( 'Provider URL resolves to a loopback address.' );
		}

		// gethostbyname() is IPv4-only: each AAAA record goes through this method as a literal, so both spellings get the
		// same rules (one level deep).
		foreach ( self::resolve_aaaa( $host ) as $ipv6 ) {
			try {
				$this->validate_url( 'https://[' . $ipv6 . ']/', true );
			} catch ( \RuntimeException ) {
				throw new \RuntimeException( 'Provider URL resolves to a private or reserved IPv6 address. To use a provider on an internal network, add its host to the perflocale/mt/trusted_hosts filter.' );
			}
		}

		return $ip;
	}

	/**
	 * Whether the site refuses to send this request to a resolved host through the HTTP proxy.
	 *
	 * The proxy resolves the host itself, so the address validate_url() judged cannot be pinned.
	 *
	 * @param string $url Request URL.
	 * @return bool
	 */
	private static function proxy_refuses( string $url ): bool {
		$proxy = new \WP_HTTP_Proxy();

		if ( ! $proxy->is_enabled() || ! $proxy->send_through_proxy( $url ) ) {
			return false;
		}

		/**
		 * Filter whether to refuse a proxied request to a custom MT provider or webhook host.
		 *
		 * Asked only for a host name PerfLocale resolved (not an IP literal or a perflocale/mt/trusted_hosts entry).
		 *
		 * @hook  perflocale/http/refuse_proxied_custom_hosts
		 * @since 1.0.7.4
		 *
		 * @param bool   $refuse Whether to refuse. Default false: the proxy's own destination policy applies.
		 * @param string $url    Request URL.
		 * @return bool
		 */
		return (bool) apply_filters( 'perflocale/http/refuse_proxied_custom_hosts', false, $url );
	}

	/**
	 * Drop the cached DNS answers {@see validate_url()} keeps for a URL's host.
	 *
	 * @param string $url Provider URL.
	 * @return void
	 */
	private static function forget_dns( string $url ): void {
		$host = wp_parse_url( $url, PHP_URL_HOST );

		if ( ! is_string( $host ) || '' === $host ) {
			return;
		}

		delete_transient( 'perflocale_dns_' . \PerfLocale\Cache\CacheManager::flush_scoped_hash( $host ) );
		delete_transient( 'perflocale_dns6_' . \PerfLocale\Cache\CacheManager::flush_scoped_hash( $host ) );
	}

	/**
	 * A hostname's AAAA records, cached like the A lookup. Fails open (dns_get_record() is disabled on some hosts; the
	 * A check still applies). Mirrored in Webhook\Delivery: keep them in sync.
	 *
	 * @param string $host Hostname (never an IP literal - the caller returns first).
	 * @return array<int, string> IPv6 literals; empty when there are none or the
	 *   lookup is unavailable.
	 */
	private static function resolve_aaaa( string $host ): array {
		if ( ! function_exists( 'dns_get_record' ) ) {
			return [];
		}

		$cache_key = 'perflocale_dns6_' . \PerfLocale\Cache\CacheManager::flush_scoped_hash( $host );
		$cached    = get_transient( $cache_key );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- dns_get_record() warns on a temporary resolver failure; the is_array() test below handles it and this lookup fails open by design.
		$records   = @dns_get_record( $host, DNS_AAAA );
		$addresses = [];

		foreach ( ( is_array( $records ) ? $records : [] ) as $record ) {
			$ipv6 = is_array( $record ) ? (string) ( $record['ipv6'] ?? '' ) : '';

			if ( $ipv6 !== '' ) {
				$addresses[] = $ipv6;
			}
		}

		set_transient( $cache_key, $addresses, 5 * MINUTE_IN_SECONDS );

		return $addresses;
	}

	/**
	 * Replace credential-shaped runs (24+ characters) in provider error text with "[REDACTED]" (Util\SecretMasker).
	 * Providers echo keys back, and the text is stored on job rows. Protected for providers outside make_request().
	 *
	 * @param string $body Truncated error body or upstream error message.
	 * @return string
	 */
	protected static function mask_credentials( string $body ): string {
		return \PerfLocale\Util\SecretMasker::mask( $body );
	}

	/**
	 * Weekly `perflocale_mt_usage_gc` handler: delete the site's and (on the main site) the network's monthly counters
	 * older than the current month and the 12 before it (all MtUsageView reads). Idempotent.
	 *
	 * @return int Number of options deleted.
	 */
	public static function gc_old_usage_counters(): int {
		$wpdb = \PerfLocale\Admin\Typed::wpdb();

		// Keep this month and the 12 before it.
		$cutoff  = gmdate( 'Y_m', strtotime( '-12 months' ) );
		$deleted = 0;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$names = (array) $wpdb->get_col(
			$wpdb->prepare(
				'SELECT option_name FROM %i WHERE option_name LIKE %s OR option_name LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( MtBudget::SITE_PREFIX ) . '%',
				$wpdb->esc_like( MtBudget::NETWORK_PREFIX ) . '%'
			)
		);

		foreach ( $names as $name ) {
			$name = (string) $name;
			// The YYYY_MM suffix.
			$suffix = substr( $name, strlen( str_starts_with( $name, MtBudget::NETWORK_PREFIX ) ? MtBudget::NETWORK_PREFIX : MtBudget::SITE_PREFIX ) );
			if ( $suffix !== '' && strcmp( $suffix, $cutoff ) < 0 ) {
				delete_option( $name );
				++$deleted;
			}
		}

		return $deleted;
	}

	/**
	 * Characters each call sends besides its texts and context, for the pre-checks and estimates (0: none).
	 *
	 * @since 1.0.8.3
	 *
	 * @param string $source_lang Source language slug.
	 * @param string $target_lang Target language slug.
	 * @param string $format      'html' or 'text'.
	 * @param bool   $context     With a context.
	 * @return int
	 */
	public function call_overhead( string $source_lang, string $target_lang, string $format = 'html', bool $context = false ): int {
		return 0;
	}

	/**
	 * Track character usage.
	 *
	 * @param string $text Text that was translated.
	 * @return void
	 */
	protected function track_usage( string $text ): void {
		$this->track_usage_chars( \PerfLocale\Util\Utf8::length( $text ) );
	}

	/**
	 * Record a success's characters for get_usage(); the monthly counter already holds every admission.
	 *
	 * @param int $chars Total characters translated.
	 * @return void
	 */
	protected function track_usage_chars( int $chars ): void {
		if ( $chars > 0 ) {
			$this->session_usage += $chars;
		}
	}

	/**
	 * Characters the current request may still send after shortcode placeholders and filters ([ cap, left ]; cap 0 =
	 * none), set by with_send_cap().
	 *
	 * @var array{0: int, 1: int}
	 */
	private static array $send = [ 0, 0 ];

	/**
	 * Limits charged with the monthly one ({@see with_send_charge()}), outer first.
	 *
	 * @var list<SendCharge>
	 */
	private static array $charges = [];


	/**
	 * Characters the service admitted for this instance's current call ({@see prepaid()}), which admit() draws first.
	 *
	 * @var int
	 */
	private int $prepaid = 0;

	/**
	 * Send attempts admit() counted in this request: MtAdmission::call()'s proof that a built-in's call sent something.
	 *
	 * @var int
	 */
	private static int $attempts = 0;

	/**
	 * The counter row the prepayment was admitted on (MtBudget::row()); another row draws nothing from it.
	 *
	 * @var string
	 */
	private string $prepaid_row = '';

	/**
	 * The counter row of the last attempt admit() counted: a retry's credit holds only on that row (month).
	 *
	 * @var string
	 */
	private string $admitted_row = '';

	/**
	 * Admit $chars under $budget, then run $fn with them as $provider's prepayment; the previous one is restored after.
	 *
	 * @internal TranslationService (MtAdmission) for a provider that is not built in.
	 * @template T
	 * @param AbstractProvider $provider Provider called.
	 * @param MtBudget         $budget   Budget of the call.
	 * @param int              $chars    Characters handed to it (> 0).
	 * @param callable(): T    $call     The provider call.
	 * @return T What $call returns.
	 * @throws NotSentException When the cap would be passed or could not be read or counted.
	 * @throws \RuntimeException What $call throws.
	 */
	final public static function prepaid( AbstractProvider $provider, MtBudget $budget, int $chars, callable $call ): mixed {
		$was = [ $provider->prepaid, $provider->prepaid_row ];

		self::admit_in( $budget, $chars );

		try {
			$provider->prepaid     = $chars;
			$provider->prepaid_row = $budget->row();

			return $call();
		} finally {
			[ $provider->prepaid, $provider->prepaid_row ] = $was;
		}
	}

	/**
	 * Run $fn with a cap on what its provider calls send in total, measured on the final provider-bound text.
	 *
	 * @template T
	 * @param int           $chars Characters (> 0).
	 * @param callable(): T $fn    The work.
	 * @return T What $fn returns.
	 */
	public static function with_send_cap( int $chars, callable $fn ): mixed {
		$was        = self::$send;
		self::$send = [ max( 1, $chars ), max( 1, $chars ) ];

		try {
			return $fn();
		} finally {
			self::$send = $was;
		}
	}

	/**
	 * Characters every limit on this send still admits: the innermost with_send_cap() and each open send charge; null
	 * when none is set. An unread charge admits 0.
	 *
	 * @since 1.0.8.2
	 * @return int|null
	 */
	public static function send_left(): ?int {
		$left = self::$send[0] > 0 ? self::$send[1] : null;

		foreach ( self::$charges as $charge ) {
			$rest = $charge->remaining() ?? 0;
			$left = PHP_INT_MAX === $rest ? $left : min( $left ?? PHP_INT_MAX, max( 0, $rest ) );
		}

		return $left;
	}

	/**
	 * Characters sent so far under the innermost with_send_cap(); 0 when no cap is set.
	 *
	 * @since 1.0.8.2
	 * @return int
	 */
	public static function send_used(): int {
		return self::$send[0] - self::$send[1];
	}

	/**
	 * Run $work with $charge open: every admission inside is held to it and to every limit already open (a run a hook
	 * starts inside another run's pair). The previous list is restored after.
	 *
	 * @since 1.0.8.3
	 * @template T
	 * @param SendCharge    $charge The limit.
	 * @param callable(): T $work   The work.
	 * @return T What $work returns.
	 */
	public static function with_send_charge( SendCharge $charge, callable $work ): mixed {
		$was = self::$charges;

		if ( ! self::charge_open( $charge ) ) {
			self::$charges[] = $charge;
		}

		try {
			return $work();
		} finally {
			self::$charges = $was;
		}
	}

	/**
	 * Whether $charge is open ({@see with_send_charge()}).
	 *
	 * @since 1.0.8.3
	 * @param SendCharge $charge The limit.
	 * @return bool
	 */
	public static function charge_open( SendCharge $charge ): bool {
		return in_array( $charge, self::$charges, true );
	}

	/**
	 * Whether every open limit still admits $chars, without charging: a pre-check that only refuses early.
	 *
	 * @since 1.0.8.3
	 * @param int $chars Characters still to send.
	 * @return bool|null Null: a limit's count could not be read.
	 */
	public static function charges_admit( int $chars ): ?bool {
		foreach ( self::$charges as $charge ) {
			$fits = $charge->check( $chars );

			if ( true !== $fits ) {
				return $fits;
			}
		}

		return true;
	}

	/**
	 * Refuse a send the send gate does not admit now (SendGate::ask()).
	 *
	 * @return void
	 * @throws \RuntimeException When withheld (code TranslationService::WITHHELD).
	 */
	public static function ask_send_gate(): void {
		SendGate::ask();
	}

	/**
	 * A text after `perflocale/machine_translation/text_before_send`; on a cleaned send a change adding markup cleaning
	 * would alter is refused (SendGate::check_before_send()).
	 *
	 * @param string $text     Text to send.
	 * @param string $provider Provider ID.
	 * @param string $lang     Target language.
	 * @return string What the filter returned.
	 * @throws \RuntimeException When refused (code TranslationService::WITHHELD), or the filter returned no string: a
	 *                           text nobody measured would be sent uncounted.
	 */
	protected function before_send( string $text, string $provider, string $lang ): mixed {
		/**
		 * Filter text before sending to machine translation (after shortcode placeholders). The text returned is what
		 * counts toward the monthly character limit and a Content ReSync run's approved total. On text from an untrusted
		 * source a change adding markup is refused; an answer that is no string sends nothing.
		 *
		 * @param string $text     Text to translate.
		 * @param string $provider Provider ID.
		 * @param string $lang     Target language.
		 */
		$out = apply_filters( 'perflocale/machine_translation/text_before_send', $text, $provider, $lang );

		/** @var mixed $out A filter may return anything; the documented string type is not a promise. */
		if ( ! is_string( $out ) ) {
			throw new \RuntimeException( esc_html__( 'A filter on the text before it is sent returned no text; nothing was sent.', 'perflocale' ) );
		}

		SendGate::check_before_send( $text, $out );

		return $out;
	}

	/**
	 * Before a provider call, on the text it sends (after shortcode placeholders and text_before_send): refuse when the
	 * send gate withholds it or it passes the request's cap. The monthly cap is admit()'s.
	 *
	 * @param int $chars Characters the call sends, counted as track_usage() counts them.
	 * @return void
	 * @throws \RuntimeException When withheld (code TranslationService::WITHHELD).
	 * @throws NotSentException When the request's cap would be passed.
	 */
	protected function guard_send( int $chars ): void {
		SendGate::ask( $this->get_id() );

		if ( self::$send[0] > 0 ) {
			if ( $chars > self::$send[1] ) {
				throw new NotSentException(
					esc_html(
						sprintf(
							/* translators: 1: characters, 2: the request's limit */
							__( 'Machine translation refused: with shortcode placeholders and filters the text to send is %1$s characters, over this request\'s limit of %2$s. Translate less text at once.', 'perflocale' ),
							number_format_i18n( $chars ),
							number_format_i18n( self::$send[0] )
						)
					)
				);
			}

			self::$send[1] -= $chars;
		}
	}

	/**
	 * Count one send attempt of $chars under the monthly cap of the budget read now, right before it goes out; a
	 * provider that sends without make_request() calls it before each attempt. Draws this call's prepayment first (same
	 * counter row only), then admits the rest. Never refunded.
	 *
	 * @since 1.0.8.1
	 * @param int $chars Characters the attempt sends.
	 * @return void
	 * @throws NotSentException When the cap would be passed or could not be read or counted; nothing may be sent then.
	 */
	protected function admit( int $chars ): void {
		if ( $chars <= 0 ) {
			return;
		}

		$budget = MtBudget::of( $this->settings, $this->get_id() );

		self::refuse_unread( $budget );

		$draw = $budget->row() === $this->prepaid_row ? min( $this->prepaid, $chars ) : 0;

		if ( $chars > $draw ) {
			self::admit_in( $budget, $chars - $draw );
		}

		$this->admitted_row = $budget->row();
		$this->prepaid     -= $draw;
		++self::$attempts;
	}

	/**
	 * Send attempts admit() counted in this request so far.
	 *
	 * @since 1.0.8.2
	 * @return int
	 */
	public static function attempts(): int {
		return self::$attempts;
	}

	/**
	 * Characters of a request's whole body and of its billed text (the strings under $key; the whole body without it),
	 * as {@see body_chars()} counts them.
	 *
	 * @param array<mixed> $args Request arguments.
	 * @param string       $key  Billed body key; '' = the whole body.
	 * @return array{0: int, 1: int}
	 */
	private static function sizes( array $args, string $key ): array {
		$body = $args['body'] ?? null;

		if ( is_string( $body ) ) {
			$type = strtolower( trim( explode( ';', self::content_type( $args['headers'] ?? null ) )[0] ) );

			if ( str_ends_with( $type, '/json' ) || str_ends_with( $type, '+json' ) ) {
				$decoded = json_decode( $body, true, 16 );
				$body    = is_array( $decoded ) ? $decoded : $body;
			} elseif ( 'application/x-www-form-urlencoded' === $type ) {
				$body = array_map( [ self::class, 'form_value' ], explode( '&', $body ) );
			}
		}

		$whole = self::body_chars( $body );

		return [ $whole, '' !== $key && is_array( $body ) && array_key_exists( $key, $body ) ? self::body_chars( $body[ $key ] ) : $whole ];
	}

	/**
	 * A form pair's decoded value, or its key when the value is empty ('text' or 'text=' carries its text in the key).
	 *
	 * @param string $pair One name=value pair.
	 * @return string
	 */
	private static function form_value( string $pair ): string {
		[ $key, $value ] = explode( '=', $pair, 2 ) + [ 1 => '' ];

		return urldecode( '' !== $value ? $value : $key );
	}

	/**
	 * The one Content-Type of request headers (an array or "Name: value" lines); '' when absent or several.
	 *
	 * @param mixed $headers Headers.
	 * @return string
	 */
	private static function content_type( mixed $headers ): string {
		if ( is_string( $headers ) ) {
			return 1 === preg_match_all( '/^[ \t]*content-type[ \t]*:[ \t]*([^\r\n]*)/im', $headers, $m ) ? trim( $m[1][0] ) : '';
		}

		$types = [];

		foreach ( is_array( $headers ) ? $headers : [] as $name => $value ) {
			if ( is_string( $name ) && 0 === strcasecmp( trim( $name ), 'content-type' ) ) {
				$types[] = is_string( $value ) ? trim( $value ) : '';
			}
		}

		return 1 === count( $types ) ? $types[0] : '';
	}

	/**
	 * Characters of a body part: a string's length (a raw body: all of it), an array's string values. Below depth 16 a
	 * part counts as its JSON length.
	 *
	 * @param mixed $body  Body part.
	 * @param int   $depth Nesting depth.
	 * @return int
	 */
	private static function body_chars( mixed $body, int $depth = 0 ): int {
		if ( is_string( $body ) ) {
			return \PerfLocale\Util\Utf8::length( $body );
		}

		if ( ! is_array( $body ) ) {
			return 0;
		}

		if ( $depth > 16 ) {
			$json = wp_json_encode( $body );

			return is_string( $json ) ? \PerfLocale\Util\Utf8::length( $json ) : 0;
		}

		$chars = 0;

		foreach ( $body as $value ) {
			$chars += self::body_chars( $value, $depth + 1 );
		}

		return $chars;
	}

	/**
	 * Count $chars under a budget's cap with its one conditional write, or refuse.
	 *
	 * @param MtBudget $budget Budget.
	 * @param int      $chars  Characters (> 0).
	 * @return void
	 * @throws NotSentException When the cap would be passed or could not be read or counted.
	 */
	public static function admit_in( MtBudget $budget, int $chars ): void {
		self::refuse_unread( $budget );

		// Every run total is read before the month is charged (a refusal costs the month nothing) and charged after it:
		// a run charge lost then over-counts the month by this attempt, never sends past any.
		$runs = self::$charges;

		foreach ( $runs as $run ) {
			self::refuse_run( $run, $run->check( $chars ) );
		}

		$admitted = $budget->admit( $chars );

		if ( null === $admitted ) {
			throw new NotSentException( esc_html__( 'Machine translation refused: the monthly character count could not be updated, so nothing was sent. Try again.', 'perflocale' ), NotSentException::UNREAD ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- An int constant.
		}

		if ( ! $admitted ) {
			$budget->limit_reached();

			throw new NotSentException( esc_html( self::over_cap( $chars, $budget->limit ) ) );
		}

		foreach ( $runs as $run ) {
			self::refuse_run( $run, $run->take( $chars ) );
		}
	}

	/**
	 * Refuse, before the first of several requests, characters that together pass an open run's total; nothing is charged.
	 *
	 * @since 1.0.8.3
	 * @param int $chars Characters still to send.
	 * @return void
	 * @throws NotSentException RUN_OVER or RUN_UNREAD.
	 */
	public static function refuse_past_runs( int $chars ): void {
		foreach ( self::$charges as $run ) {
			self::refuse_run( $run, $run->check( $chars ) );
		}
	}

	/**
	 * Refuse an attempt the run's total does not admit (false: over it; null: its count is unknown).
	 *
	 * @param SendCharge $run    The run's total.
	 * @param bool|null  $answer check() or take().
	 * @return void
	 * @throws NotSentException RUN_OVER or RUN_UNREAD.
	 */
	private static function refuse_run( SendCharge $run, ?bool $answer ): void {
		if ( true === $answer ) {
			return;
		}

		if ( null === $answer ) {
			throw new NotSentException( esc_html( $run::unread_text() ), NotSentException::RUN_UNREAD ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped here.
		}

		$e = new NotSentException(
			esc_html(
				sprintf(
					/* translators: %s: the number of characters approved for the run. */
					__( 'Not sent: this run reached the %s characters you approved. Run the estimate again to approve more.', 'perflocale' ),
					number_format_i18n( $run->approved() )
				)
			),
			NotSentException::RUN_OVER
		);
		$e->approved = $run->approved();

		throw $e;
	}

	/**
	 * Refuse a budget whose cap could not be read.
	 *
	 * @param MtBudget $budget Budget.
	 * @return void
	 * @throws NotSentException When it could not be read.
	 */
	public static function refuse_unread( MtBudget $budget ): void {
		if ( $budget->unread ) {
			NotSentException::refuse_unread( $budget );
		}
	}

	/**
	 * The refusal of a send whose cap or month counter could not be read.
	 *
	 * @param MtBudget $budget Budget.
	 * @return string
	 */
	public static function unread( MtBudget $budget ): string {
		return $budget->network ? __( 'The network limit could not be read; nothing was sent. Try again.', 'perflocale' ) : __( 'The monthly character limit could not be read; nothing was sent. Try again.', 'perflocale' );
	}

	/**
	 * The refusal of a send that would pass the monthly cap.
	 *
	 * @param int $chars Characters required.
	 * @param int $limit Monthly limit.
	 * @return string
	 */
	public static function over_cap( int $chars, int $limit ): string {
		return sprintf(
			/* translators: %1$s: Characters required, %2$s: Monthly limit */
			__( 'Monthly character limit would be exceeded (~%1$s characters required, limit %2$s). Translation blocked to prevent overage charges.', 'perflocale' ),
			number_format_i18n( $chars ),
			number_format_i18n( $limit )
		);
	}

	/**
	 * Retry-After in seconds (RFC 9110 10.2.3): 1*DIGIT (more than 10 digits = PHP_INT_MAX), or an HTTP-date (IMF-fixdate,
	 * rfc850, asctime) taken against the response's own Date when it parses; null for anything else (never strtotime()).
	 *
	 * @param mixed $header Retry-After value; an array (repeated header) is null.
	 * @param mixed $date   The response's Date header.
	 * @return int|null Seconds, 0 for a past date; null when unusable.
	 */
	public static function retry_after( mixed $header, mixed $date = null ): ?int {
		if ( ! is_string( $header ) ) {
			return null;
		}

		$value = trim( $header );

		if ( '' === $value || strlen( $value ) > 64 ) {
			return null;
		}

		if ( 1 === preg_match( '/^[0-9]++$/D', $value ) ) {
			$digits = ltrim( $value, '0' );

			return strlen( $digits ) > 10 ? PHP_INT_MAX : (int) $digits;
		}

		$at = self::http_date( $value );

		if ( null === $at ) {
			return null;
		}

		$now = is_string( $date ) && strlen( $date ) <= 64 ? self::http_date( trim( $date ) ) : null;

		return max( 0, $at - ( $now ?? time() ) );
	}

	/**
	 * Unix time of an HTTP-date in one of the three forms; null for any other text or an impossible date.
	 *
	 * @param string $value Date text.
	 * @return int|null
	 */
	private static function http_date( string $value ): ?int {
		$value = (string) preg_replace( '/ {2,}+/', ' ', $value );
		$utc   = new \DateTimeZone( 'UTC' );

		foreach ( [ 'D, d M Y H:i:s \G\M\T', 'l, d-M-y H:i:s \G\M\T', 'D M j H:i:s Y' ] as $format ) {
			$parsed = \DateTimeImmutable::createFromFormat( '!' . $format, $value, $utc );
			$errors = \DateTimeImmutable::getLastErrors();

			// PHP 8.2+ answers false when there was nothing to report.
			if ( false === $parsed || ( is_array( $errors ) && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) || $parsed->format( $format ) !== $value ) {
				continue;
			}

			return $parsed->getTimestamp();
		}

		return null;
	}
}
