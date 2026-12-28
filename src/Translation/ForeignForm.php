<?php
/**
 * Saves another post than the one a submitted form is for.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Some SEO plugins take their fields from the request in every `save_post`, whichever post that is: a translation
 * PerfLocale saves in the same request would get the SEO text of the form's post.
 */
final class ForeignForm {

	/** Fields without which those plugins' `save_post` listeners do nothing. */
	private const FIELDS = [
		// All in One SEO.
		'aioseo-post-settings'                    => true,
		'aioseo-quick-robots-submitted'           => true,
		'aioseo-bulk-robots-submitted'            => true,
		// SEOPress.
		'seopress_metabox_classic_fallback_nonce' => true,
		'seopress_cpt_nonce'                      => true,
		'seopress_content_analysis_nonce'         => true,
		'seopress_primary_category_nonce'         => true,
		'seopress_title_edit_nonce'               => true,
		// Slim SEO.
		'ss_nonce'                                => true,
		'ss_primary_term_nonce'                   => true,
		'ss_redirection_nonce'                    => true,
		// The SEO Framework.
		'autodescription'                         => true,
		'autodescription-quick'                   => true,
		'autodescription-bulk'                    => true,
		// Its Extension Manager.
		'tsfem-inpost-settings'                   => true,
		'tsfem-pm-quick'                          => true,
		'tsfem-pm-bulk'                           => true,
	];

	/**
	 * Run a save of PerfLocale's own with those fields out of `$_POST` and `$_REQUEST`; what was taken is put back.
	 *
	 * @template T
	 * @param callable $write The save.
	 * @phpstan-param callable(): T $write
	 * @return mixed Its return value.
	 * @phpstan-return T
	 */
	public static function without( callable $write ): mixed {
		// phpcs:disable WordPress.Security.NonceVerification -- Each plugin checks its own nonce; the values are not used here.
		$post    = array_intersect_key( $_POST, self::FIELDS );
		$request = array_intersect_key( $_REQUEST, self::FIELDS );

		if ( [] === $post && [] === $request ) {
			return $write();
		}

		$_POST    = array_diff_key( $_POST, $post );
		$_REQUEST = array_diff_key( $_REQUEST, $request );

		try {
			return $write();
		} finally {
			$_POST    = self::put_back( $_POST, $post );
			$_REQUEST = self::put_back( $_REQUEST, $request );
		}
		// phpcs:enable
	}

	/**
	 * Add the taken fields that are still absent. An empty one counts as absent: SEOPress adds its nonce empty when it finds none.
	 *
	 * @param array<mixed> $now   The request's fields.
	 * @param array<mixed> $taken Fields taken out.
	 * @return array<mixed>
	 */
	private static function put_back( array $now, array $taken ): array {
		return array_filter( array_intersect_key( $now, $taken ), static fn( mixed $value ): bool => '' !== $value ) + $taken + $now;
	}
}
