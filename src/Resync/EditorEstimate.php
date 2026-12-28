<?php
/**
 * The block editor's inline estimate of "Resync from source" and "Resync all translations".
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Resync;

use PerfLocale\Admin\ResyncEntry;
use PerfLocale\Admin\ResyncLinks;
use PerfLocale\Admin\ResyncNotices;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The AJAX action `perflocale_resync_estimate`: the press's estimate step without leaving the editor. It stores the
 * same run request as the button's estimate step, so its Start is the estimate step's Start; a run that sends nothing
 * is answered `now` and the panel posts the button itself, which starts it at once.
 *
 * @internal
 */
final class EditorEstimate {

	/**
	 * Answer one estimate: `{start: 'now'}`, or `{notice: {status, text, start, links, title, lines, refusal}}`; the
	 * panel lists `lines`, `text` is the same as one string.
	 *
	 * @return void
	 */
	public static function handle(): void {
		if ( ! current_user_can( 'perflocale_translate' ) ) {
			wp_send_json_error( [ 'message' => __( 'You do not have permission to do this.', 'perflocale' ) ], 403 );
		}

		$method = strtoupper( sanitize_text_field( Scalar::str( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_text_field() is the sanitiser; the value is only compared.

		if ( 'POST' !== $method ) {
			wp_send_json_error( [ 'message' => __( 'This runs only when you press the button.', 'perflocale' ) ], 405 );
		}

		// The body's nonce only, read as check_ajax_referer() reads it (_ajax_nonce first); that helper also takes the URL's.
		$field = isset( $_POST['_ajax_nonce'] ) ? '_ajax_nonce' : '_wpnonce';
		$nonce = isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) : '';

		// The target the nonce is bound to.
		$post_id = max( 0, Scalar::int( wp_unslash( $_POST['post'] ?? 0 ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- A non-negative integer through Scalar::int(); verified next.
		$lang    = sanitize_key( Scalar::str( wp_unslash( $_POST['lang'] ?? 'all' ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- sanitize_key() is the sanitiser; verified next.
		$lang    = '' === $lang ? 'all' : $lang;

		if ( ! wp_verify_nonce( $nonce, ResyncLinks::action( $post_id, $lang ) ) ) {
			wp_send_json_error( [ 'message' => __( 'This page expired. Reload it and press the button again.', 'perflocale' ) ], 403 );
		}

		$prepared = Runs::prepare(
			[
				'post_id'  => $post_id,
				'language' => $lang,
			]
		);

		if ( $prepared instanceof \WP_Error ) {
			wp_send_json_success( [ 'notice' => self::notice( 'warning', $prepared->get_error_message() ) ] );
		}

		if ( Runs::starts_at_once( $prepared ) ) {
			wp_send_json_success( [ 'start' => 'now' ] );
		}

		$token = RunRequest::create( RunRequest::KIND_POST, $prepared['args'], $prepared['estimate'], ResyncEntry::back_url( 'edit', $post_id ), ResyncLinks::resync_url( $post_id, $lang, 'edit' ) );

		if ( '' === $token ) {
			wp_send_json_success( [ 'notice' => self::notice( 'warning', __( 'The estimate could not be stored. Try again.', 'perflocale' ) ) ] );
		}

		$view   = ResyncNotices::estimate_view( $prepared, $token );
		$editor = ResyncNotices::editor_notice( $view );
		$start  = null;
		$links  = [];

		foreach ( $editor['actions'] as $action ) {
			if ( '' !== $view['start'] && $action['url'] === $view['start'] ) {
				$start = $action;
			} elseif ( $action['url'] !== $view['cancel'] ) {
				$links[] = $action;
			}
		}

		$notice            = self::notice( $editor['status'], $editor['text'] );
		$notice['start']   = $start;
		$notice['links']   = $links;
		$notice['title']   = $view['title'];
		$notice['lines']   = array_values( array_filter( array_column( $view['lines'], 'text' ), static fn ( string $t ): bool => '' !== $t ) );
		$notice['refusal'] = $view['refusal'];

		wp_send_json_success( [ 'notice' => $notice ] );
	}

	/**
	 * A notice without actions.
	 *
	 * @param string $status info, warning or error.
	 * @param string $text   Plain text.
	 * @return array{status: string, text: string, start: array{label: string, url: string, nonce: string}|null, links: list<array{label: string, url: string, nonce: string}>, title: string, lines: list<string>, refusal: string}
	 */
	private static function notice( string $status, string $text ): array {
		return [
			'status'  => $status,
			'text'    => $text,
			'start'   => null,
			'links'   => [],
			'title'   => '',
			'lines'   => [],
			'refusal' => '',
		];
	}
}
