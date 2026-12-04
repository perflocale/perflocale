<?php
/**
 * Post types whose post_content belongs to the host plugin (a form definition), which machine translation and XLIFF
 * never send or take as text.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\MachineTranslation;

use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bundled add-ons declare such types in `addons/<add-on>/host-documents.php`; the filter can add more. Cold: MT, XLIFF
 * and ReSync paths load it through the PSR-4 fallback.
 */
final class HostDocuments {

	/**
	 * The bundled form add-ons' types, covered even when their declaration file is missing (a partial upload).
	 */
	private const BUNDLED = [ 'wpforms', 'wpcf7_contact_form' ];

	/**
	 * Memo per blog: the filter may answer per site.
	 *
	 * @var array<int, list<string>>
	 */
	private static array $memo = [];

	/**
	 * Whether a post type's content is a host document.
	 *
	 * @param string $post_type Post type.
	 * @return bool
	 * @throws \RuntimeException When the declarations cannot be read.
	 */
	public static function covers( string $post_type ): bool {
		return '' !== $post_type && in_array( $post_type, self::types(), true );
	}

	/**
	 * The declared host document post types, then the filter's additions (a bundled declaration cannot be removed).
	 *
	 * @return list<string>
	 * @throws \RuntimeException When the declarations cannot be read.
	 */
	public static function types(): array {
		$blog = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;

		if ( isset( self::$memo[ $blog ] ) ) {
			return self::$memo[ $blog ];
		}

		$declared = self::declared();

		/**
		 * Post types whose post_content is another plugin's document (a form, a configuration), which machine translation
		 * and XLIFF never send or import as text. Add a type; the bundled form add-ons' types always stay.
		 *
		 * @hook  perflocale/mt/host_document_post_types
		 * @since 1.0.8.1
		 *
		 * @param list<string> $types Post types.
		 */
		$filtered = apply_filters( 'perflocale/mt/host_document_post_types', $declared );

		self::$memo[ $blog ] = array_values( array_unique( array_merge( $declared, self::added( $filtered ) ) ) );

		return self::$memo[ $blog ];
	}

	/**
	 * The filter's additions; a non-array answer adds nothing.
	 *
	 * @param mixed $answer The filter's answer.
	 * @return list<string>
	 */
	private static function added( mixed $answer ): array {
		return is_array( $answer ) ? Scalar::strings( $answer ) : [];
	}

	/**
	 * The message a path shows for a host document it does not send.
	 *
	 * @return string
	 */
	public static function message(): string {
		return __( 'Not sent for machine translation: this is a form definition, not text. Translate the form\'s texts in its own editor.', 'perflocale' );
	}

	/**
	 * Clear the memo (tests, and a site switch that changes the filter).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$memo = [];
	}

	/**
	 * The bundled types plus those the add-ons declare; an unreadable folder or declaration throws, so no caller sends on
	 * a failed read.
	 *
	 * @return list<string>
	 * @throws \RuntimeException When the add-on folder or a declaration cannot be read.
	 */
	private static function declared(): array {
		$files = glob( dirname( __DIR__, 2 ) . '/addons/*/host-documents.php' );
		$types = self::BUNDLED;

		if ( false === $files ) {
			throw new \RuntimeException( esc_html__( 'The add-on folder could not be read, so nothing was sent. Try again.', 'perflocale' ) );
		}

		foreach ( $files as $file ) {
			$list = is_readable( $file ) ? include $file : null;

			if ( ! is_array( $list ) ) {
				throw new \RuntimeException( esc_html__( 'An add-on file could not be read, so nothing was sent. Try again.', 'perflocale' ) );
			}

			$types = array_merge( $types, Scalar::strings( $list ) );
		}

		return array_values( array_unique( array_filter( $types, static fn( string $t ): bool => '' !== $t ) ) );
	}
}
