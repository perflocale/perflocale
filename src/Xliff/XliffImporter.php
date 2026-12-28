<?php
/**
 * XLIFF 2.0 importer.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Xliff;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Imports XLIFF 2.0 translations: units with ids `post-{id}-{field}` update the trgLang translation of that post in
 * one save per post, with entity declarations refused and size limits checked before parsing.
 */
final class XliffImporter {

	/**
	 * Largest XLIFF document load() accepts, in bytes (32 MB): the DOM's memory is libxml's, outside memory_limit.
	 * Measurements: docs-ai/11-code-rationale.md, "XliffImporter: input limits".
	 */
	public const MAX_BYTES = 33554432;

	/**
	 * Most `<unit>` elements load() accepts: each costs DOM memory and can cost a post write.
	 */
	public const MAX_UNITS = 30000;

	/**
	 * Most markup items (tags, end tags, comments, CDATA, instructions, attributes) load() accepts: libxml's DOM memory
	 * per element is outside memory_limit.
	 */
	public const MAX_NODES = 1000000;

	/**
	 * Most attributes on one element: libxml 2.9 checks duplicates in quadratic time.
	 */
	public const MAX_ATTRIBUTES = 64;

	/**
	 * Mark on a translation an import creates: \PerfLocale\Translation\CreationMark::KEY, as a literal so reading a
	 * constant here does not load that class.
	 */
	public const CREATING_META_KEY = '_perflocale_xliff_creating';

	/** CreationMark recovery outcomes as report causes. */
	private const RECOVERY_CAUSES = [
		'stopped'       => XliffImportErrors::RECOVERY_STOPPED_DRAFT,
		'trashed'       => XliffImportErrors::RECOVERY_TRASHED,
		'not_trashed'   => XliffImportErrors::RECOVERY_NOT_TRASHED,
		'edited'        => XliffImportErrors::RECOVERY_EDITED_DRAFT,
		'cannot_delete' => XliffImportErrors::RECOVERY_CANNOT_DELETE,
		'left'          => XliffImportErrors::RECOVERY_LEFT_DRAFT,
		'unchecked'     => XliffImportErrors::RECOVERY_UNCHECKED,
		'guid_pending'  => XliffImportErrors::RECOVERY_GUID_PENDING,
	];

	/**
	 * With a message limit, most bytes the kept messages take as JSON: the job result holding them is capped at 64 KB.
	 */
	public const ERROR_BYTES = 32768;

	/**
	 * @param bool $least Store the file untrusted whatever the current user holds (an import job's payload_least()).
	 */
	public function __construct( private bool $least = false ) {}

	/**
	 * Import translations from XLIFF content in one run.
	 *
	 * @param string $xliff_content XLIFF XML string.
	 * @return array{imported: int, skipped: int, errors: array<string>}
	 *
	 * @throws XliffFormatException As load().
	 * @throws \RuntimeException    If PHP lacks ext-dom or ext-libxml, or the languages could not be read (503): the server's fault.
	 */
	public function import( string $xliff_content ): array {
		[ $dom, $target_slug ] = $this->load( $xliff_content );

		$state = $this->apply( $dom, $target_slug );

		return [
			'imported' => $state['imported'],
			'skipped'  => $state['skipped'],
			'errors'   => $state['errors'],
		];
	}

	/**
	 * Check and parse a document, writing nothing: size limits before parsing, entity declarations refused, trgLang
	 * resolved.
	 *
	 * @param string $xliff_content XLIFF XML string.
	 * @return array{0: \DOMDocument, 1: string} The document and the target language slug.
	 *
	 * @throws XliffFormatException If the payload is empty, is over MAX_BYTES,
	 *                             MAX_NODES or MAX_UNITS, does not parse as XML,
	 *                             declares XML entities, or its target language
	 *                             is unknown, ambiguous or disagrees with the
	 *                             export's stamp. Callers that catch
	 *                             `\RuntimeException` still catch it.
	 * @throws \RuntimeException   If PHP lacks ext-dom or ext-libxml, or the languages could not be read (503): the server's fault.
	 */
	public function load( string $xliff_content ): array {
		// loadXML() throws a raw ValueError on an empty string: refuse it with the usual exception.
		if ( trim( $xliff_content ) === '' ) {
			throw new XliffFormatException(
				esc_html__( 'XLIFF content is empty.', 'perflocale' )
			);
		}

		// A PHP build without ext-dom would fail with "Class DOMDocument not found"; name the remedy instead, as a
		// RuntimeException (5xx: the upload is fine).
		if ( ! class_exists( '\DOMDocument' ) || ! function_exists( 'libxml_use_internal_errors' ) ) {
			throw new \RuntimeException(
				esc_html__( 'XLIFF import needs the PHP dom and libxml extensions, which are not installed on this server. Ask your host to enable the php-xml package.', 'perflocale' )
			);
		}

		// Size limits before parsing: nothing is loaded or written for a file over one.
		$this->check_limits( $xliff_content );

		// Prevent XXE attacks.
		$previous = libxml_use_internal_errors( true );

		$dom = new \DOMDocument();

		// LIBXML_NONET: no network, no external entities. Never LIBXML_NOENT, which enables entity substitution.
		$loaded = $dom->loadXML( $xliff_content, LIBXML_NONET | LIBXML_NOCDATA );

		if ( ! $loaded ) {
			$errors = libxml_get_errors();
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );

			$messages = array_map( fn( $e ) => trim( $e->message ), $errors );

			throw new XliffFormatException(
				sprintf(
					/* translators: %s: Error messages */
					esc_html__( 'Invalid XLIFF XML: %s', 'perflocale' ),
					esc_html( implode( '; ', $messages ) )
				)
			);
		}

		libxml_use_internal_errors( $previous );

		// Refuse declared internal entities ("billion laughs" expansion): PerfLocale files declare none.
		if ( $dom->doctype && $dom->doctype->entities && $dom->doctype->entities->length > 0 ) {
			throw self::entity_refusal(); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped in entity_refusal().
		}

		// The decoded count: the byte checks before parsing see no `<unit` in UTF-16 and other encodings.
		if ( $dom->getElementsByTagName( 'unit' )->length > self::MAX_UNITS ) {
			throw self::limit_refusal( 'units' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped in limit_refusal().
		}

		// The unit id names the source post; the text goes to its translation in this one language, never over the source.
		$root        = $dom->getElementsByTagName( 'xliff' )->item( 0 );
		$target_slug = $root instanceof \DOMElement ? $this->resolve_target( $root->getAttribute( 'trgLang' ), $root->getAttributeNS( XliffExporter::STAMP_NS, 'target' ) ) : '';

		if ( $target_slug === '' ) {
			throw new XliffFormatException(
				esc_html__( 'XLIFF trgLang attribute is missing or does not match any active language; refusing to import (it would otherwise overwrite source content).', 'perflocale' )
			);
		}

		return [ $dom, $target_slug ];
	}

	/**
	 * Apply a loaded document post by post from $from's position: each post's units reach its translation in one
	 * write, so a stop between posts never leaves one half-written.
	 *
	 * @param \DOMDocument         $dom         Document from load().
	 * @param string               $target_slug Target language slug from load().
	 * @param array<string, mixed> $from        A state this method returned, to resume from; [] to start.
	 * @param (callable(array<string, mixed>, int): bool)|null $before_post True stops the run before that post.
	 * @param int                  $max_errors  Most messages kept (0: all), within ERROR_BYTES; the rest are counted in
	 *                                          errors_more.
	 * @param bool                 $titles      Whether messages may name a post the user can edit by its title.
	 * @return array{done: int, posts: int, imported: int, skipped: int, refused: int, errors: array<int, string>, errors_more: int, first_error: string}
	 *         Finished when done equals posts. refused counts the posts SamePost refused; first_error is the first one's message.
	 */
	public function apply( \DOMDocument $dom, string $target_slug, array $from = [], ?callable $before_post = null, int $max_errors = 0, bool $titles = true ): array {
		[ $posts, $plan_skipped ] = self::plan( $dom );

		$total   = count( $posts );
		$resumed = self::resumed( $from, $total );
		$state   = $resumed ?? [
			'done'        => 0,
			'posts'       => $total,
			'imported'    => 0,
			'skipped'     => $plan_skipped,
			'refused'     => 0,
			'errors'      => [],
			'errors_more' => 0,
			'first_error' => '',
		];
		$start   = $state['done'];
		$bytes   = $max_errors > 0 ? strlen( (string) wp_json_encode( $state['errors'] ) ) : 0;
		$plugin  = \PerfLocale\Plugin::get_instance();
		$manager = new \PerfLocale\Translation\PostTranslationManager( $plugin->get( 'cache' ), $plugin->get( 'settings' ) );
		$guard   = self::original_guard( $dom, $target_slug );

		// A title only for a post the user can edit and read (as the export); never for a missing post.
		$title_for = static function ( int $id, string $cause = '' ) use ( $titles ): string {
			$other = XliffImportErrors::OTHER_POST === $cause;
			$post  = $id > 0 && ( $titles || ( $other && is_post_publicly_viewable( $id ) ) ) ? get_post( $id ) : null;

			if ( ! $post instanceof \WP_Post || ! \PerfLocale\Util\ObjectPermission::edit_narrowed( $id ) || ! \PerfLocale\Util\ObjectPermission::read_narrowed( $id ) ) {
				return '';
			}

			return $other && '' === $post->post_title ? __( '(no title)', 'perflocale' ) : (string) $post->post_title;
		};

		for ( $i = $start; $i < $total; $i++ ) {
			if ( null !== $before_post && $before_post( $state, $posts[ $i ][0] ) ) {
				break;
			}

			$report = new XliffImportErrors();

			$open  = [];
			$fresh = [];

			// Before anything of the post is recovered, created or written, in every run.
			$cause = self::not_the_post( $posts[ $i ][0], $posts[ $i ][1] );

			// A resumed run's first post may have been stopped inside the creation of its translation; a translation
			// edited since keeps its text.
			if ( '' !== $cause ) {
				[ $imported, $skipped ] = self::refuse_post( $posts[ $i ][0], $posts[ $i ][1], $cause, $report );
				$refused                = XliffImportErrors::OTHER_POST === $cause && $skipped < count( $posts[ $i ][1] );
				$state['refused']      += $refused ? 1 : 0;

				if ( null !== $resumed && $i === $start && XliffImportErrors::OTHER_POST === $cause ) {
					self::note_unfinished( $manager, $posts[ $i ][0], $target_slug, $posts[ $i ][1], $report );
				}
			} elseif ( null !== $resumed && $i === $start && ! self::recover_creation( $manager, $posts[ $i ][0], $target_slug, $posts[ $i ][1], $report, $open, $fresh ) ) {
				[ $imported, $skipped ] = [ 0, count( $posts[ $i ][1] ) ];
			} else {
				// A resumed run's first post may have been saved before the stop: an identical save is skipped.
				[ $imported, $skipped ] = $this->apply_post( $posts[ $i ][1], $target_slug, $manager, $report, null !== $resumed && $i === $start, $guard, $open, $fresh );
			}

			$post = $imported > 0 ? get_post( $posts[ $i ][0] ) : null;

			if ( $post instanceof \WP_Post && SamePost::changed( $post, $posts[ $i ][1] ) ) {
				$report->add( XliffImportErrors::CHANGED_SINCE, $posts[ $i ][0], '' );
			}

			// A creation whose copy failed again kept its mark until its post was done, so a stop before here redoes the copy.
			foreach ( $open as $id => $mark ) {
				if ( \PerfLocale\Util\ObjectPermission::edit_narrowed( $id ) ) {
					delete_post_meta( $id, self::CREATING_META_KEY, $mark );
				}
			}

			$state['imported'] += $imported;
			$state['skipped']  += $skipped;

			foreach ( $report->messages( $title_for ) as $message ) {
				if ( XliffImportErrors::OTHER_POST === $cause && '' === $state['first_error'] ) {
					$state['first_error'] = $message;
				}

				$size = $max_errors > 0 ? strlen( (string) wp_json_encode( $message ) ) + 1 : 0;

				if ( $max_errors > 0 && ( count( $state['errors'] ) >= $max_errors || $bytes + $size > self::ERROR_BYTES ) ) {
					++$state['errors_more'];
				} else {
					$state['errors'][] = $message;
					$bytes            += $size;
				}
			}

			$state['done'] = $i + 1;
		}

		return $state;
	}

	/**
	 * Why nothing of a post may be written, before any write: it cannot be read, or it is not the post the file was
	 * exported from; else ''.
	 *
	 * @param int                     $post_id Post the unit ids name.
	 * @param array<int, \DOMElement> $units   Its units.
	 * @return string A cause.
	 */
	private static function not_the_post( int $post_id, array $units ): string {
		$post = get_post( $post_id );

		if ( ! $post instanceof \WP_Post ) {
			return XliffImportErrors::NOT_FOUND;
		}

		if ( SamePost::matches( $post, $units ) ) {
			return '';
		}

		return \PerfLocale\Util\ObjectPermission::edit_narrowed( $post_id ) ? XliffImportErrors::OTHER_POST : XliffImportErrors::CANNOT_EDIT;
	}

	/**
	 * Report every unit of a post that has a translation, writing nothing.
	 *
	 * @param int                     $post_id Post the unit ids name.
	 * @param array<int, \DOMElement> $units   Its units.
	 * @param string                  $cause   Why.
	 * @param XliffImportErrors       $report  Collects them.
	 * @return array{0: int, 1: int} Units imported (0) and units skipped (without a translation).
	 */
	private static function refuse_post( int $post_id, array $units, string $cause, XliffImportErrors $report ): array {
		$detail  = XliffImportErrors::OTHER_POST === $cause ? SamePost::file_title( $units ) : '';
		$skipped = 0;

		foreach ( $units as $unit ) {
			$filled = false;

			foreach ( $unit->getElementsByTagName( 'target' ) as $target ) {
				$filled = $filled || '' !== trim( $target->textContent );
			}

			if ( $filled ) {
				$report->add( $cause, $post_id, $unit->getAttribute( 'id' ), 0, $detail );
			} else {
				++$skipped;
			}
		}

		return [ 0, $skipped ];
	}

	/**
	 * Report the translation a stopped creation left half-made, of a post now refused: its copy steps do not run, and one
	 * the user may not see is named nowhere.
	 *
	 * @param \PerfLocale\Translation\PostTranslationManager $manager     Manager.
	 * @param int                                            $source_id   Source post.
	 * @param string                                         $target_slug Target language slug.
	 * @param array<int, \DOMElement>                        $units       The post's units, named in the report.
	 * @param XliffImportErrors                              $report      Collects it.
	 * @return void
	 */
	private static function note_unfinished( \PerfLocale\Translation\PostTranslationManager $manager, int $source_id, string $target_slug, array $units, XliffImportErrors $report ): void {
		foreach ( \PerfLocale\Translation\CreationMark::stale( $source_id, $target_slug ) as $row ) {
			if ( (int) $manager->get_translation_id( $source_id, $target_slug ) !== $row['id'] || ! \PerfLocale\Helper::user_can_view_object( $row['id'] ) ) {
				continue;
			}

			foreach ( $units as $unit ) {
				$report->add( XliffImportErrors::RECOVERY_COPY_FAILED, $source_id, $unit->getAttribute( 'id' ), $row['id'] );
			}
		}
	}

	/**
	 * The cause refusing a unit whose target existed before this import, for an unstamped (older or hand-made) file:
	 * ORIGINAL_POST for the default language, NO_DEFAULT_LANGUAGE when none is set (fail closed), else ''.
	 * A stamped export names its target on purpose.
	 *
	 * @param \DOMDocument $dom         Document from load().
	 * @param string       $target_slug Target language slug from load().
	 * @return string
	 */
	private static function original_guard( \DOMDocument $dom, string $target_slug ): string {
		$root = $dom->getElementsByTagName( 'xliff' )->item( 0 );

		if ( $root instanceof \DOMElement && '' !== trim( $root->getAttributeNS( XliffExporter::STAMP_NS, 'target' ) ) ) {
			return '';
		}

		/** @var \PerfLocale\Database\Repository\LanguageRepository $repo */
		$repo    = \PerfLocale\Plugin::get_instance()->get( 'lang_repo' );
		$default = $repo->get_default();
		$slug    = is_object( $default ) && is_string( $default->slug ?? null ) ? $default->slug : '';

		if ( '' === $slug ) {
			return XliffImportErrors::NO_DEFAULT_LANGUAGE;
		}

		return $slug === $target_slug ? XliffImportErrors::ORIGINAL_POST : '';
	}

	/**
	 * The posts to apply, in the order of their first applied unit, each with its units in file order; and the units
	 * skipped up front: an id not of the form post-{id}-{field}, or a repeated id (only its last occurrence applies).
	 *
	 * @param \DOMDocument $dom Document.
	 * @return array{0: array<int, array{0: int, 1: array<int, \DOMElement>}>, 1: int}
	 */
	private static function plan( \DOMDocument $dom ): array {
		$units = [];
		$last  = [];

		foreach ( $dom->getElementsByTagName( 'unit' ) as $unit ) {
			$last[ $unit->getAttribute( 'id' ) ] = count( $units );
			$units[]                             = $unit;
		}

		$by_post = [];
		$skipped = 0;

		foreach ( $units as $index => $unit ) {
			$unit_id = $unit->getAttribute( 'id' );

			if ( ! preg_match( '/^post-(\d+)-(title|content|excerpt)$/', $unit_id, $matches ) || $last[ $unit_id ] !== $index ) {
				++$skipped;
				continue;
			}

			$by_post[ (int) $matches[1] ][] = $unit;
		}

		$posts = [];

		foreach ( $by_post as $post_id => $post_units ) {
			$posts[] = [ $post_id, $post_units ];
		}

		return [ $posts, $skipped ];
	}

	/**
	 * A state to resume from, or null to start: $from is empty or does not fit this document.
	 *
	 * @param array<string, mixed> $from  A state apply() returned.
	 * @param int                  $total Posts in this document.
	 * @return array{done: int, posts: int, imported: int, skipped: int, refused: int, errors: array<int, string>, errors_more: int, first_error: string}|null
	 */
	private static function resumed( array $from, int $total ): ?array {
		if ( [] === $from ) {
			return null;
		}

		$done = $from['done'] ?? null;

		if ( ! is_int( $done ) || $done < 0 || $done > $total || ( $from['posts'] ?? null ) !== $total ) {
			// A failed import's result has no `done`: its Retry starts again on purpose.
			if ( null !== $done ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Operator-facing diagnostic for a checkpoint that does not match the file.
				error_log( 'PerfLocale XLIFF import: the stored progress does not match the file, so the import starts again at the first post.' );
			}

			return null;
		}

		return [
			'done'        => $done,
			'posts'       => $total,
			'imported'    => \PerfLocale\Admin\Typed::int( $from['imported'] ?? 0 ),
			'skipped'     => \PerfLocale\Admin\Typed::int( $from['skipped'] ?? 0 ),
			'refused'     => \PerfLocale\Admin\Typed::int( $from['refused'] ?? 0 ),
			'errors'      => \PerfLocale\Admin\Typed::strs( $from['errors'] ?? [] ),
			'errors_more' => \PerfLocale\Admin\Typed::int( $from['errors_more'] ?? 0 ),
			'first_error' => is_string( $from['first_error'] ?? null ) ? $from['first_error'] : '',
		];
	}

	/**
	 * Apply one source post's units: the checks per unit, then one wp_update_post() of its target translation.
	 *
	 * @param array<int, \DOMElement>                        $units       The post's units, in file order.
	 * @param string                                         $target_slug Target language slug.
	 * @param \PerfLocale\Translation\PostTranslationManager $manager     Writes through it.
	 * @param XliffImportErrors                              $report      Collects the units not applied.
	 * @param bool                                           $skip_same   No save when the translation already holds every value.
	 * @param string                                         $guard       Cause refusing a target that existed before this import (original_guard()), or ''.
	 * @param array<int, string>                             $open        Kept creation marks by translation, resealed after its save.
	 * @param array<int, true>                               $fresh       Translations this import created (a stopped run's draft).
	 * @return array{0: int, 1: int} Units imported and units skipped.
	 */
	private function apply_post( array $units, string $target_slug, \PerfLocale\Translation\PostTranslationManager $manager, XliffImportErrors $report, bool $skip_same, string $guard = '', array &$open = [], array $fresh = [] ): array {
		$skipped   = 0;
		$target_id = 0;
		/** @var array{post_title?: string, post_content?: string, post_excerpt?: string} $fields Unslashed, sanitised values. */
		$fields = [];
		/** @var array<string, int> $held Unit ids applied, each mapped to the post ID it names. */
		$held = [];
		/** @var list<array{0: string, 1: int, 2: string, 3: string}> $parsed Units with a target: id, post, field, text. */
		$parsed = [];
		/** @var array<string, true> $partial Columns with a segment left untranslated. */
		$partial = [];

		foreach ( $units as $unit ) {
			$unit_id = $unit->getAttribute( 'id' );

			if ( ! preg_match( '/^post-(\d+)-(title|content|excerpt)$/', $unit_id, $matches ) ) {
				continue;
			}

			$post_id = (int) $matches[1];
			$field   = $matches[2];

			if ( $unit->getElementsByTagName( 'segment' )->length === 0 ) {
				++$skipped;
				continue;
			}

			// A unit's content is its <segment>/<ignorable> children in order (XLIFF 2.0 2.1); an untranslated segment
			// falls back to its <source>, which only a new translation takes. Untranslated too: a copied source still marked initial.
			$parts      = [];
			$has_target = false;

			foreach ( $unit->childNodes as $child ) {
				if ( ! $child instanceof \DOMElement ) {
					continue;
				}

				if ( $child->localName !== 'segment' && $child->localName !== 'ignorable' ) {
					continue;
				}

				$target = $child->getElementsByTagName( 'target' )->item( 0 );
				$source = $child->getElementsByTagName( 'source' )->item( 0 );
				$copied = 'initial' === $child->getAttribute( 'state' ) && trim( $target->textContent ?? '' ) === trim( $source->textContent ?? '' );

				if ( $target instanceof \DOMElement && trim( $target->textContent ) !== '' && ! $copied ) {
					$parts[]    = $target->textContent;
					$has_target = true;
					continue;
				}

				if ( $source instanceof \DOMElement ) {
					$parts[] = $source->textContent;

					if ( 'segment' === $child->localName && '' !== trim( $source->textContent ) ) {
						$partial[ 'post_' . $field ] = true;
					}
				}
			}

			if ( ! $has_target ) {
				++$skipped;
				continue;
			}

			$parsed[] = [ $unit_id, $post_id, $field, implode( '', $parts ) ];
		}

		// Every content and excerpt unit is judged before anything is created: a refused one creates no translation.
		$refused = [];

		foreach ( $parsed as $i => [ $unit_id, $post_id, $field, $translated_text ] ) {
			$source_post = 'title' === $field ? null : get_post( $post_id );

			if ( $source_post instanceof \WP_Post && \PerfLocale\Util\ObjectPermission::edit_narrowed( $post_id ) ) {
				// Markup kses cannot check (it failed) is refused as unsafe.
				try {
					$refusal         = self::refusal( $field, $translated_text, $source_post, $target_slug, $manager, $this->least );
					$parsed[ $i ][3] = $translated_text;
				} catch ( \PerfLocale\Translation\KsesFailed $e ) {
					$refusal = [ XliffImportErrors::UNSAFE_MARKUP, '' ];
				}

				if ( null !== $refusal ) {
					$refused[ $unit_id ] = $refusal;
				}
			}
		}

		foreach ( $parsed as [ $unit_id, $post_id, $field, $translated_text ] ) {
			// The unit id is the SOURCE post; verify it exists.
			$source_post = get_post( $post_id );

			if ( ! $source_post ) {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					error_log( sprintf( 'PerfLocale XLIFF import: source post %d not found.', $post_id ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				}
				$report->add( XliffImportErrors::NOT_FOUND, $post_id, $unit_id );
				continue;
			}

			// Edit rights on the source post the file names, host-narrowed as on export; the copy source is checked at creation below.
			if ( ! \PerfLocale\Util\ObjectPermission::edit_narrowed( $post_id ) ) {
				$report->add( XliffImportErrors::CANNOT_EDIT, $post_id, $unit_id );
				continue;
			}

			if ( isset( $refused[ $unit_id ] ) ) {
				$report->add( $refused[ $unit_id ][0], $post_id, $unit_id, 0, $refused[ $unit_id ][1] );
				continue;
			}

			// The target-language translation of the source, created when missing (a first import).
			$target_id = (int) $manager->get_translation_id( $post_id, $target_slug );

			if ( ! $target_id && [] !== $refused ) {
				$report->add( XliffImportErrors::NOT_CREATED, $post_id, $unit_id );
				continue;
			}

			if ( ! $target_id ) {
				// Check the copy source, not only the post the unit names.
				$copy_from = $manager->get_copy_source_id( $post_id, $target_slug );

				if ( $copy_from > 0 && ! \PerfLocale\Helper::user_can_copy_translation_source( $copy_from ) ) {
					// A copy source the user may not open is named nowhere.
					if ( \PerfLocale\Helper::user_can_view_object( $copy_from ) ) {
						$report->add( XliffImportErrors::CANNOT_EDIT_COPY_SOURCE, $post_id, $unit_id, $copy_from );
					} else {
						$report->add( XliffImportErrors::COPY_SOURCE_UNAVAILABLE, $post_id, $unit_id );
					}
					continue;
				}

				// The new post takes the copy source's type: that type's create capability.
				if ( $copy_from > 0 && ! \PerfLocale\Helper::user_can_create_like( $copy_from ) ) {
					$report->add( XliffImportErrors::CANNOT_CREATE, $post_id, $unit_id );
					continue;
				}

				$recovered = [];
				$created   = \PerfLocale\Translation\CreationMark::create( $manager, $post_id, $target_slug, true, \PerfLocale\Enum\SourceType::Manual, $was_created, $recovered );

				// A stopped import's draft of this pair, recovered first.
				$named = self::nameable( $recovered );

				foreach ( $named as $draft => $outcome ) {
					$report->add( self::RECOVERY_CAUSES[ $outcome ] ?? XliffImportErrors::RECOVERY_KEPT_DRAFT, $post_id, $unit_id, (int) $draft );
				}

				\PerfLocale\Translation\CreationMark::acknowledge( $post_id, $target_slug, $named === $recovered );

				if ( $created === false ) {
					// Logged whatever WP_DEBUG says: the reported error points here.
					error_log( sprintf( 'PerfLocale XLIFF import: could not create the %s translation of post %d (%s).', $target_slug, $post_id, $unit_id ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
					$report->add( XliffImportErrors::CREATE_FAILED, $post_id, $unit_id );
					continue;
				}

				$target_id = $created;

				if ( true === $was_created ) {
					$fresh[ $created ] = true;
				}
			}

			// Only a target that existed before this import: one it created for an earlier unit is no original.
			if ( '' !== $guard && $target_id !== $post_id && ! isset( $fresh[ $target_id ] ) ) {
				$report->add( $guard, $post_id, $unit_id, 0, $target_slug );
				continue;
			}

			// The target language is the post's own: the text would overwrite the original.
			if ( $target_id === $post_id ) {
				$report->add( XliffImportErrors::SOURCE_LANGUAGE, $post_id, $unit_id, 0, $target_slug );
				continue;
			}

			// Permission is checked on the TARGET post being written; the host can refuse, not grant.
			if ( ! \PerfLocale\Util\ObjectPermission::edit_narrowed( $target_id ) ) {
				if ( \PerfLocale\Helper::user_can_view_object( $target_id ) ) {
					$report->add( XliffImportErrors::CANNOT_EDIT_TRANSLATION, $post_id, $unit_id, $target_id );
				} else {
					$report->add( XliffImportErrors::TRANSLATION_UNAVAILABLE, $post_id, $unit_id );
				}
				continue;
			}

			switch ( $field ) {
				case 'title':
					// Not sanitize_text_field(): it deletes %XX sequences ("100%25 off" would become "100 off").
					$fields['post_title'] = \PerfLocale\Helper::sanitize_plain_text_field( $translated_text );
					break;

				case 'content':
				case 'excerpt':
					// The translation's own builder layout, as the source's above.
					$builder = 'content' === $field ? \PerfLocale\MachineTranslation\BuilderLayout::owner( $target_id ) : '';

					if ( '' !== $builder ) {
						$report->add( XliffImportErrors::BUILDER_LAYOUT, $post_id, $unit_id, 0, $builder );
						continue 2;
					}

					// The user's rules: as given with unfiltered_html, else the MT allowlist (wp_update_post() applies kses by
					// capability too). A unit kses cannot clean (it failed) is refused as unsafe markup.
					try {
						if ( 'excerpt' === $field ) {
							$fields['post_excerpt'] = $this->raw_ok() ? $translated_text : $this->clean( $translated_text );
							break;
						}

						if ( $this->raw_ok() ) {
							$fields['post_content'] = $translated_text;
							break;
						}

						require_once __DIR__ . '/../Translation/SourceTrust.php';
						$fields['post_content'] = \PerfLocale\Translation\ProtectedUnits::sanitize_around( $translated_text, \PerfLocale\Translation\SourceTrust::read( $post_id ), fn( string $html ): string => $this->clean( $html ) );
					} catch ( \PerfLocale\Translation\KsesFailed $e ) {
						$report->add( XliffImportErrors::UNSAFE_MARKUP, $post_id, $unit_id );
						continue 2;
					}
					break;
			}

			// A partly translated text replaces only the original's own text, never a translation; a failed read keeps it too.
			$column = 'post_' . $field;

			if ( isset( $partial[ $column ] ) && ! isset( $fresh[ $target_id ] ) && ! self::still_copied( $source_post, $target_id, $field ) ) {
				// An earlier run may have stored this text: with its links mapped and cleaned by the save.
				$links = 'content' === $field && \PerfLocale\Plugin::get_instance()->settings()->content_links_enabled();
				$saved = $links ? \PerfLocale\Translation\ContentLinks::map( $fields[ $column ] ?? '', $post_id, $target_slug, $target_id, 'wp_navigation' === $source_post->post_type ? 'navigation' : 'xliff' )['content'] : ( $fields[ $column ] ?? '' );

				if ( ! self::holds( $target_id, [ $column => wp_unslash( \PerfLocale\Util\Scalar::str( sanitize_post_field( $column, wp_slash( $saved ), $target_id, 'db' ) ) ) ] ) ) {
					unset( $fields[ $column ] );
					$report->add( XliffImportErrors::UNFINISHED, $post_id, $unit_id );
					continue;
				}
			}

			$held[ $unit_id ] = $post_id;
		}

		if ( [] === $held ) {
			return [ 0, $skipped ];
		}

		// Links to posts with a published translation point at it, before the same-text skip (setting off: no class loaded).
		$links_mapped  = [];
		$links_missed  = [];
		$links_written = false;
		$links_unit    = '';
		$links_source  = 0;
		$links_writer  = 'xliff';

		foreach ( $held as $held_unit => $held_post ) {
			if ( str_ends_with( $held_unit, '-content' ) ) {
				$links_unit   = $held_unit;
				$links_source = $held_post;
			}
		}

		if ( isset( $fields['post_content'] ) && $links_source > 0 && \PerfLocale\Plugin::get_instance()->settings()->content_links_enabled() ) {
			$links_writer = 'wp_navigation' === get_post_type( $links_source ) ? 'navigation' : $links_writer;
			$links        = \PerfLocale\Translation\ContentLinks::map( $fields['post_content'], $links_source, $target_slug, $target_id, $links_writer );

			if ( $links['failed'] ) {
				$report->add( XliffImportErrors::LINKS_NOT_UPDATED, $links_source, $links_unit );
			}

			$fields['post_content'] = $links['content'];
			$links_mapped           = $links['mapped'];
			$links_missed           = $links['not_mapped'];
		}

		$source_id   = (int) reset( $held );
		$source_hash = \PerfLocale\Translation\OutdatedSettle::stored_hash( $source_id );

		if ( ! $skip_same || ! self::holds( $target_id, $fields ) ) {
			// One wp_slash() before one wp_update_post() (textContent is unslashed and wp_update_post() unslashes). An empty
			// page_template keeps the stored one: a template the theme lacks would stop the save before its hooks.
			$postarr                  = $fields;
			$postarr['ID']            = $target_id;
			$postarr['page_template'] = '';

			// A kept mark follows this save's row once it is written, before the save_post listeners run (and after them, below).
			$reseal = isset( $open[ $target_id ] ) ? static function ( mixed $post_id ) use ( $target_id, &$open ): void {
				if ( is_numeric( $post_id ) && (int) $post_id === $target_id && isset( $open[ $target_id ] ) ) {
					$open[ $target_id ] = \PerfLocale\Translation\CreationMark::reseal( $target_id, $open[ $target_id ] );
				}
			} : null;

			if ( null !== $reseal ) {
				add_action( 'post_updated', $reseal, PHP_INT_MIN, 1 );
			}

			$unkeep = null;

			// Core would rename a published translation whose slug a same-language draft holds.
			require_once __DIR__ . '/../MachineTranslation/SlugPin.php';
			$unpin = \PerfLocale\MachineTranslation\SlugPin::keep( $target_id );

			try {
				// Outdated is settled below: the file may be older than the source.
				\PerfLocale\Translation\ContentChangeDetector::hold_flag( $target_id );

				// A column no unit wrote keeps its stored bytes: core's merge would run the saver's kses on it again.
				require_once __DIR__ . '/../Translation/UnwrittenPin.php';
				$unkeep = \PerfLocale\Translation\UnwrittenPin::keep( $target_id, $postarr );

				$result = wp_update_post( wp_slash( $postarr ), true );
			} finally {
				$unpin();
				\PerfLocale\Translation\ContentChangeDetector::release_flag( $target_id );

				if ( null !== $unkeep ) {
					$unkeep();
				}

				if ( null !== $reseal ) {
					remove_action( 'post_updated', $reseal, PHP_INT_MIN );
				}
			}

			if ( is_wp_error( $result ) ) {
				// Logged whatever WP_DEBUG says: the reported error points here.
				error_log( sprintf( 'PerfLocale XLIFF import: failed to update post %d (%s): %s', $target_id, implode( ', ', array_keys( $held ) ), $result->get_error_message() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log

				// Every held unit is reported, under the post its id names.
				foreach ( $held as $held_unit_id => $held_source_id ) {
					$report->add( XliffImportErrors::SAVE_FAILED, $held_source_id, (string) $held_unit_id );
				}

				return [ 0, $skipped ];
			}

			$links_written = true;
		}

		if ( $links_written && ( [] !== $links_mapped || [] !== $links_missed ) ) {
			\PerfLocale\Translation\ContentLinks::written( $target_id, $links_source, $target_slug, $links_mapped, $links_missed, $links_writer );
		}

		$source = get_post( $source_id );

		if ( $source instanceof \WP_Post && self::exported_as_is( $units, $source ) && self::applied_in_full( array_diff_key( $fields, $partial ), $source, $target_id ) ) {
			\PerfLocale\Translation\OutdatedSettle::settle( $source, $target_id, $target_slug, $source_hash );
		}

		if ( isset( $fields['post_content'] ) && \PerfLocale\Translation\BlockTemplateSupport::is_template_type( (string) get_post_type( $target_id ) ) ) {
			\PerfLocale\Translation\TemplateBlockRefs::content_replaced( $target_id );
		}

		// A kept mark fingerprints the row this save left, so a stop before the caller drops it redoes the copy, not "edited".
		if ( isset( $open[ $target_id ] ) ) {
			$open[ $target_id ] = \PerfLocale\Translation\CreationMark::reseal( $target_id, $open[ $target_id ] );
		}

		return [ count( $held ), $skipped ];
	}

	/**
	 * Whether every source text the file holds of a post, translated or not, is the post's text now.
	 *
	 * @param array<int, \DOMElement> $units  The post's units.
	 * @param \WP_Post                $source The source post.
	 * @return bool
	 */
	private static function exported_as_is( array $units, \WP_Post $source ): bool {
		$stored = [
			'title'   => $source->post_title,
			'content' => $source->post_content,
			'excerpt' => $source->post_excerpt,
		];

		foreach ( $units as $unit ) {
			$field = substr( (string) strrchr( $unit->getAttribute( 'id' ), '-' ), 1 );
			$text  = '';

			foreach ( $unit->childNodes as $child ) {
				if ( $child instanceof \DOMElement && in_array( $child->localName, [ 'segment', 'ignorable' ], true ) ) {
					$text .= $child->getElementsByTagName( 'source' )->item( 0 )->textContent ?? '';
				}
			}

			// An XML parser reads every line end as \n.
			if ( isset( $stored[ $field ] ) && str_replace( [ "\r\n", "\r" ], "\n", $stored[ $field ] ) !== $text ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether every text the source has was translated into the post: none missing or refused, no page builder's layout beside it.
	 *
	 * @param array<string, string> $fields    The texts applied in full, by column.
	 * @param \WP_Post              $source    The source post.
	 * @param int                   $target_id The translation.
	 * @return bool
	 */
	private static function applied_in_full( array $fields, \WP_Post $source, int $target_id ): bool {
		foreach ( [ 'post_title', 'post_content', 'post_excerpt' ] as $column ) {
			if ( '' !== trim( (string) $source->{$column} ) && '' === trim( $fields[ $column ] ?? '' ) ) {
				return false;
			}
		}

		return '' === \PerfLocale\MachineTranslation\BuilderLayout::owner( $source->ID ) && '' === \PerfLocale\MachineTranslation\BuilderLayout::owner( $target_id );
	}

	/**
	 * Why a content or excerpt unit is refused against its source, before any write: [ cause, detail ], or null. Content
	 * for an untrusted source loses its block custom CSS, as a copy of that source does.
	 *
	 * @param string                                         $field       'content' or 'excerpt'.
	 * @param string                                         $text        The unit's text; set to the text to write.
	 * @param \WP_Post                                       $source      Source post.
	 * @param string                                         $target_slug Target language slug.
	 * @param \PerfLocale\Translation\PostTranslationManager $manager     Reads the translation and its copy source.
	 * @param bool                                           $least       The file is stored untrusted.
	 * @return array{0: string, 1: string}|null
	 */
	private static function refusal( string $field, string &$text, \WP_Post $source, string $target_slug, \PerfLocale\Translation\PostTranslationManager $manager, bool $least = false ): ?array {
		// A host document's content and excerpt are the host plugin's data, never a file's text.
		if ( \PerfLocale\MachineTranslation\HostDocuments::covers( $source->post_type ) ) {
			return [ XliffImportErrors::HOST_DOCUMENT, '' ];
		}

		// A page builder's copy in post_content is not written: the builder renders its own layout. A translation still to
		// be created copies the copy source's layout.
		if ( 'content' === $field ) {
			$copy    = (int) $manager->get_translation_id( $source->ID, $target_slug ) > 0 ? 0 : $manager->get_copy_source_id( $source->ID, $target_slug );
			$builder = \PerfLocale\MachineTranslation\BuilderLayout::owner( $source->ID );
			$builder = '' === $builder && $copy > 0 ? \PerfLocale\MachineTranslation\BuilderLayout::owner( $copy ) : $builder;

			if ( '' !== $builder ) {
				return [ XliffImportErrors::BUILDER_LAYOUT, $builder ];
			}
		}

		$verdict = self::source_verdict( $source );
		$trusted = ! $least && $verdict->with_actor();
		$stored  = (string) ( 'content' === $field ? $source->post_content : $source->post_excerpt );

		// Both sides, so that a file with or without it matches the source's blocks. The writers' trust alone: a trusted source's
		// marked blocks stay whole for every importer.
		if ( 'content' === $field && ! $verdict->as_stored() ) {
			$stored = \PerfLocale\Translation\SourceVerdict::without_block_css( $stored );
			$text   = \PerfLocale\Translation\SourceVerdict::without_block_css( $text );
		}

		// A file is third-party text: markup the source's unit does not hold byte for byte must be inside the MT allowlist.
		$checked = 'content' === $field ? self::outside_protected( $text, $source ) : $text;

		if ( self::adds_markup( $checked, $trusted ? $stored : '' ) ) {
			return [ XliffImportErrors::UNSAFE_MARKUP, '' ];
		}

		// Blocks, block attributes and shortcodes as the source has them, for every importer: the file is third-party text.
		return ImportStructure::changes( $text, $stored, $trusted ) ? [ XliffImportErrors::CHANGED_STRUCTURE, '' ] : null;
	}

	/**
	 * Whether the file's text is stored as given: not a least-trust payload, and the user holds unfiltered_html.
	 *
	 * @return bool
	 */
	private function raw_ok(): bool {
		return ! $this->least && current_user_can( 'unfiltered_html' );
	}

	/**
	 * The MT allowlist, then for a least-trust payload core's post KSES too: the save skips it for a user with unfiltered_html.
	 *
	 * @param string $html Imported text.
	 * @return string
	 * @throws \PerfLocale\Translation\KsesFailed When either gave no whole result.
	 */
	private function clean( string $html ): string {
		$clean = \PerfLocale\MachineTranslation\TranslationService::sanitize_mt_html( $html );

		return $this->least ? \PerfLocale\Translation\KsesFailed::unless_cleaned( 'wp_kses_post', $clean ) : $clean;
	}

	/**
	 * The trust verdict on the source post's writers.
	 *
	 * @param \WP_Post $post Source post.
	 * @return \PerfLocale\Translation\SourceVerdict
	 */
	private static function source_verdict( \WP_Post $post ): \PerfLocale\Translation\SourceVerdict {
		require_once __DIR__ . '/../Translation/SourceTrust.php';

		return \PerfLocale\Translation\SourceTrust::verdict( (int) $post->ID );
	}

	/**
	 * The text with each block byte-identical to one of the source's protected units (ProtectedUnits rules) masked, when
	 * the source's author and last editor have `unfiltered_html`: those bytes are the source's, not the file's.
	 *
	 * @param string   $text   Imported content.
	 * @param \WP_Post $source Source post.
	 * @return string
	 */
	private static function outside_protected( string $text, \WP_Post $source ): string {
		if ( ! \PerfLocale\Translation\BlockSkipFilter::may_have_marker( $text ) ) {
			return $text;
		}

		require_once __DIR__ . '/../Translation/SourceTrust.php';

		$units = \PerfLocale\Translation\ProtectedUnits::of_source( (string) $source->post_content, \PerfLocale\Translation\SourceTrust::verdict( (int) $source->ID ) );
		$spans = [] === $units ? [] : \PerfLocale\Translation\ProtectedUnits::spans( $text, $units );

		if ( [] === $spans ) {
			return $text;
		}

		return \PerfLocale\Translation\ProtectedUnits::splice( $text, $spans, static fn(): string => '<!-- perflocale-hold-' . wp_generate_uuid4() . ' -->' )[0];
	}

	/**
	 * Whether an imported text adds markup outside the MT allowlist or a script construct the source's text lacks.
	 *
	 * @param string $text   Imported text.
	 * @param string $source The source post's stored text.
	 * @return bool
	 */
	private static function adds_markup( string $text, string $source ): bool {
		if ( ! str_contains( $text, '<' ) ) {
			return false;
		}

		require_once __DIR__ . '/../MachineTranslation/HeldMarkup.php';

		return \PerfLocale\MachineTranslation\HeldMarkup::adds_markup( $text, $source ) || [] !== \PerfLocale\Resync\WriteTripwire::added( [ $text ], [ $source ] );
	}

	/**
	 * A creation of this source's translation a stopped worker left linked (CREATING_META_KEY older than a lease): its
	 * copy steps run again while its row is unchanged, with the creation's rights; else reported. An unlinked draft is
	 * left to CreationMark (recovered by the pair's next creation).
	 *
	 * @param \PerfLocale\Translation\PostTranslationManager $manager     Manager.
	 * @param int                                            $source_id   Source post.
	 * @param string                                         $target_slug Target language slug.
	 * @param array<int, \DOMElement>                        $units       The post's units, named in a report.
	 * @param XliffImportErrors                              $report      Collects what was kept.
	 * @param array<int, string>                             $open        Set to translation => mark kept because its copy
	 *                                                                    failed twice; the caller drops it after the post.
	 * @param array<int, true>                               $fresh       Set to each stopped creation's unchanged translation.
	 * @return bool False when the post's units must not be applied: its translation was edited since.
	 */
	private static function recover_creation( \PerfLocale\Translation\PostTranslationManager $manager, int $source_id, string $target_slug, array $units, XliffImportErrors $report, array &$open = [], array &$fresh = [] ): bool {
		$apply = true;
		$note  = static function ( string $cause, int $id, string $detail = '' ) use ( $report, $units, $source_id ): void {
			foreach ( $units as $unit ) {
				$report->add( $cause, $source_id, $unit->getAttribute( 'id' ), $id, $detail );
			}
		};

		// The stopped creation's unlinked draft, also when the pair was linked since; left for a user who may edit the source.
		$drafts = \PerfLocale\Util\ObjectPermission::edit_narrowed( $source_id ) ? \PerfLocale\Translation\CreationMark::recover_pair( $source_id, $target_slug ) : [];

		$named  = self::nameable( $drafts );

		foreach ( $named as $draft => $outcome ) {
			$note( self::RECOVERY_CAUSES[ $outcome ] ?? XliffImportErrors::RECOVERY_KEPT_DRAFT, (int) $draft );
		}

		\PerfLocale\Translation\CreationMark::acknowledge( $source_id, $target_slug, $named === $drafts );

		foreach ( \PerfLocale\Translation\CreationMark::stale( $source_id, $target_slug ) as $row ) {
			$id = $row['id'];

			if ( (int) $manager->get_translation_id( $source_id, $target_slug ) !== $id ) {
				continue;
			}

			if ( ! self::may_finish( $manager, $source_id, $id ) ) {
				// One the user may not see is named nowhere; the units' own checks report the post.
				if ( \PerfLocale\Helper::user_can_view_object( $id ) ) {
					$note( XliffImportErrors::RECOVERY_CANNOT_FINISH, $id );
				}
				continue;
			}

			if ( \PerfLocale\Translation\CreationMark::unchanged( $id, $row['seal'] ) ) {
				$fresh[ $id ] = true;

				// One retry: a second failure is reported and the copy warning stays on the translation.
				$kept   = [];
				$retry  = [];
				$again  = [];
				$failed = self::complete_creation( $manager, $id, $source_id, $target_slug, $kept );
				$failed = null === $failed ? null : self::complete_creation( $manager, $id, $source_id, $target_slug, $retry, $again );
				$kept   = array_values( array_unique( array_merge( $kept, $again ) ) );

				if ( null !== $failed ) {
					$note( XliffImportErrors::RECOVERY_COPY_FAILED, $id, \PerfLocale\Translation\CopyFailureWatch::items( $failed ) );
				}

				// The first run's (a retry would count what that run copied) and the retry's it also reported failed; beside a failure too.
				if ( [] !== $kept ) {
					$note( XliffImportErrors::RECOVERY_KEPT_SET, $id, \PerfLocale\Translation\CopyFailureWatch::items( array_map( static fn( string $step ): array => [ 'step' => $step ], $kept ) ) );
				}

				if ( null !== $failed ) {
					$open[ $id ] = $row['mark'];
					continue;
				}
			} else {
				$note( XliffImportErrors::RECOVERY_EDITED_TRANSLATION, $id );
				$apply = false;
			}

			if ( \PerfLocale\Util\ObjectPermission::edit_narrowed( $id ) ) {
				delete_post_meta( $id, self::CREATING_META_KEY, $row['mark'] );
			}
		}

		return $apply;
	}

	/**
	 * The stopped creation's drafts a message may name: those the user can see, and 0 (it could not be read).
	 *
	 * @param array<int, string> $drafts Draft => outcome.
	 * @return array<int, string>
	 */
	private static function nameable( array $drafts ): array {
		return array_filter( $drafts, static fn( int $id ): bool => $id <= 0 || \PerfLocale\Helper::user_can_view_object( $id ), ARRAY_FILTER_USE_KEY );
	}

	/**
	 * Whether the current user may finish a stopped creation: the rights apply_post() checks before creating it.
	 *
	 * @param \PerfLocale\Translation\PostTranslationManager $manager   Manager.
	 * @param int                                            $source_id Source post the unit names.
	 * @param int                                            $id        The translation.
	 * @return bool
	 */
	private static function may_finish( \PerfLocale\Translation\PostTranslationManager $manager, int $source_id, int $id ): bool {
		if ( ! \PerfLocale\Util\ObjectPermission::edit_narrowed( $source_id ) || ! \PerfLocale\Util\ObjectPermission::edit_narrowed( $id ) ) {
			return false;
		}

		// The post the copy steps read: as PostTranslationWrites::resolve_source_post(), the group's default-language one.
		$repo      = \PerfLocale\Plugin::get_instance()->get( 'lang_repo' );
		$default   = method_exists( $repo, 'get_default' ) ? $repo->get_default() : null;
		$slug      = is_object( $default ) && is_string( $default->slug ?? null ) ? $default->slug : '';
		$copy_from = '' !== $slug ? (int) ( $manager->get_translations( $source_id )[ $slug ] ?? 0 ) : 0;
		$copy_from = $copy_from > 0 && get_post( $copy_from ) instanceof \WP_Post ? $copy_from : $source_id;

		return \PerfLocale\Helper::user_can_copy_translation_source( $copy_from )
			&& \PerfLocale\Helper::user_can_create_like( $copy_from );
	}

	/**
	 * Run a stopped creation's copy steps again; a key the translation holds gets further rows only after its held rows
	 * matched the original's in order; its featured image and each taxonomy's terms it holds are kept.
	 *
	 * @param \PerfLocale\Translation\PostTranslationManager $manager     Manager.
	 * @param int                                            $id          Translation post.
	 * @param int                                            $source_id   Source post.
	 * @param string                                         $target_slug Target language slug.
	 * @param array<int, string>                             $kept_steps  Set to the steps kept because the translation holds them.
	 * @param array<int, string>                             $reported    Set to the kept steps also reported failed.
	 * @phpstan-impure
	 * @return array<int, mixed>|null The failed steps (perflocale/translation/meta_copy_failed for the translation), or null.
	 */
	private static function complete_creation( \PerfLocale\Translation\PostTranslationManager $manager, int $id, int $source_id, string $target_slug, array &$kept_steps = [], array &$reported = [] ): ?array {
		$held = [];

		// Without a key get_post_meta() answers the stored strings, as maybe_serialize() writes them.
		foreach ( (array) get_post_meta( $id ) as $key => $values ) {
			foreach ( (array) $values as $value ) {
				$held[ (string) $key ][] = is_scalar( $value ) ? (string) $value : '';
			}
		}

		$kept = [];

		// As TranslationService::complete_creation(): held rows match the original's in order; at a mismatch the key is a person's.
		$skip = static function ( $check, $object_id, $meta_key, $meta_value = null ) use ( $id, &$held, &$kept ) {
			if ( ! is_numeric( $object_id ) || (int) $object_id !== $id || ! is_string( $meta_key ) || ! isset( $held[ $meta_key ] ) ) {
				return $check;
			}

			if ( isset( $kept[ $meta_key ] ) ) {
				return false;
			}

			if ( [] === $held[ $meta_key ] ) {
				return $check;
			}

			$stored = maybe_serialize( $meta_value );

			if ( ( is_scalar( $stored ) ? (string) $stored : '' ) === reset( $held[ $meta_key ] ) ) {
				array_shift( $held[ $meta_key ] );
			} else {
				$kept[ $meta_key ] = true;
			}

			return false;
		};

		add_filter( 'add_post_metadata', $skip, 1, 4 );

		try {
			$steps      = [];
			$failed     = \PerfLocale\Translation\CopyFailureWatch::run(
				$id,
				static function () use ( $id, $manager, $source_id, $target_slug, &$steps, &$reported ): void {
					\PerfLocale\Translation\RedoKeep::run( $id, static fn() => $manager->complete_imported_translation( $id, $source_id, $target_slug ), $steps, $reported );
				}
			);
			$kept_steps = $steps ?? [];
			$reported ??= [];

			return $failed;
		} finally {
			remove_filter( 'add_post_metadata', $skip, 1 );
		}
	}

	/**
	 * Whether a translation's column is the original's text, as stored or as a copy is cleaned.
	 *
	 * @param \WP_Post $source    The original.
	 * @param int      $target_id Its translation.
	 * @param string   $field     'title', 'content' or 'excerpt'.
	 * @return bool
	 */
	private static function still_copied( \WP_Post $source, int $target_id, string $field ): bool {
		require_once __DIR__ . '/../Translation/SourceTrust.php';
		$read = \PerfLocale\Translation\SourceTrust::read( $source->ID );

		try {
			[ $text, $copy ] = match ( $field ) {
				'title'   => [ $source->post_title, $read->title() ],
				'content' => [ $source->post_content, $read->content() ],
				default   => [ $source->post_excerpt, $read->excerpt() ],
			};

			// Its holds() is false when the original's row could not be read.
			return $read->holds( $source->post_content ) && ( self::holds( $target_id, [ 'post_' . $field => $text ] ) || self::holds( $target_id, [ 'post_' . $field => $copy ] ) );
		} catch ( \PerfLocale\Translation\KsesFailed $e ) {
			return false;
		}
	}

	/**
	 * Whether the post already holds every value.
	 *
	 * @param int                   $post_id Post ID.
	 * @param array<string, string> $fields  Field => value.
	 * @return bool
	 */
	private static function holds( int $post_id, array $fields ): bool {
		$post = get_post( $post_id );

		if ( ! $post instanceof \WP_Post ) {
			return false;
		}

		$stored = [
			'post_title'   => $post->post_title,
			'post_content' => $post->post_content,
			'post_excerpt' => $post->post_excerpt,
		];

		foreach ( $fields as $key => $value ) {
			if ( ( $stored[ $key ] ?? null ) !== $value ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Refuse a document over MAX_BYTES, in an encoding the byte counts cannot read, with a DOCTYPE that can bring
	 * entities, or over MAX_NODES or MAX_UNITS, without building a DOM: substr_count( "<unit" ) is an upper bound, and
	 * only a file over it pays for the exact count.
	 *
	 * @param string $xml XLIFF XML string.
	 * @throws XliffFormatException When a limit is exceeded.
	 */
	private function check_limits( string $xml ): void {
		if ( strlen( $xml ) > self::MAX_BYTES ) {
			throw self::limit_refusal( 'bytes' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped in limit_refusal().
		}

		$text = self::countable_text( $xml );

		if ( self::brings_entities( $text ) ) {
			throw self::entity_refusal(); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped in entity_refusal().
		}

		// Before the unit count: its XMLReader pass parses too.
		if ( self::over_markup( $text ) ) {
			throw self::limit_refusal( 'nodes' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped in limit_refusal().
		}

		if ( substr_count( $text, '<unit' ) <= self::MAX_UNITS ) {
			return;
		}

		if ( $this->count_units( $xml, self::MAX_UNITS + 1 ) > self::MAX_UNITS ) {
			throw self::limit_refusal( 'units' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped in limit_refusal().
		}
	}

	/**
	 * The text the byte checks read: the document itself in UTF-8, US-ASCII, ISO-8859-n or windows-125n (every byte
	 * below 0x80 is that ASCII character), its one-byte-per-unit copy in UTF-16 (U+4E22 holds a quote byte). Anything
	 * else is refused: EBCDIC and UTF-7 hide `<`, UTF-32 and Shift_JIS-style trail bytes fake quotes or `]]>`.
	 *
	 * @param string $xml XLIFF XML string.
	 * @return string
	 * @throws XliffFormatException When the encoding is refused or the UTF-16 text cannot be read.
	 */
	private static function countable_text( string $xml ): string {
		$order = '';
		$start = 0;

		if ( str_starts_with( $xml, "\xEF\xBB\xBF" ) ) {
			$start = 3;
		} elseif ( str_starts_with( $xml, "\xFF\xFE" ) || str_starts_with( $xml, "<\0" ) ) {
			$order = 'LE';
			$start = str_starts_with( $xml, "\xFF\xFE" ) ? 2 : 0;
		} elseif ( str_starts_with( $xml, "\xFE\xFF" ) || str_starts_with( $xml, "\0<" ) ) {
			$order = 'BE';
			$start = str_starts_with( $xml, "\xFE\xFF" ) ? 2 : 0;
		}

		if ( '' === $order ) {
			$start += strspn( $xml, " \t\r\n", $start );
			$head   = substr( $xml, $start, 256 );
		} else {
			// The ASCII prefix of the UTF-16 text: the declaration is ASCII. A zero second unit is UTF-32.
			$head = '';
			$stop = min( strlen( $xml ) - 1, $start + 512 );

			for ( $i = $start; $i < $stop; $i += 2 ) {
				$low  = 'LE' === $order ? $xml[ $i ] : $xml[ $i + 1 ];
				$high = 'LE' === $order ? $xml[ $i + 1 ] : $xml[ $i ];

				if ( "\0" !== $high || "\0" === $low ) {
					break;
				}

				$head .= $low;
			}

			if ( strlen( $head ) < 2 ) {
				$head = '';
			}
		}

		if ( ! str_starts_with( $head, '<' ) || ! self::allowed_encoding( $head, $order ) ) {
			throw new XliffFormatException( esc_html__( 'XLIFF import refused: the file is not XML saved as UTF-8, UTF-16 or a single-byte ISO-8859 or Windows encoding. Save it as a UTF-8 XLIFF file and import it again.', 'perflocale' ) );
		}

		if ( '' === $order ) {
			return $xml;
		}

		$text = self::utf16_ascii( $xml, $start, 'LE' === $order );

		if ( null === $text ) {
			throw new XliffFormatException( esc_html__( 'XLIFF import refused: this server cannot read UTF-16 XLIFF files. Save the file as UTF-8 and import it again.', 'perflocale' ) );
		}

		return $text;
	}

	/**
	 * Each UTF-16 code unit as one byte: an ASCII one as itself, any other as 0x81. Neither mbstring nor iconv: a
	 * plugin's mb_convert_encoding() polyfill calls iconv(), which may be missing too.
	 *
	 * @param string $utf16 The document.
	 * @param int    $start Offset of the first code unit (after a BOM).
	 * @param bool   $le    Little-endian.
	 * @return string|null Null when PCRE fails.
	 */
	private static function utf16_ascii( string $utf16, int $start, bool $le ): ?string {
		$map = [];

		for ( $c = 1; $c < 128; $c++ ) {
			$map[ sprintf( $le ? "%02x00\xFF" : "00%02x\xFF", $c ) ] = chr( $c );
		}

		$end = $start + ( ( strlen( $utf16 ) - $start ) & ~1 );
		$out = '';

		// Hex units ended by 0xFF, so strtr() meets every unit at its own offset; 256 KiB slices of the document itself
		// (no copy of it) bound the temporaries, so the peak is the half-size result plus about 1.3 MiB.
		for ( $at = $start; $at < $end; $at += 262144 ) {
			$part = preg_replace( '/[0-9a-f]{4}\xFF/', "\x81", strtr( chunk_split( bin2hex( substr( $utf16, $at, min( 262144, $end - $at ) ) ), 4, "\xFF" ), $map ) );

			if ( ! is_string( $part ) ) {
				return null;
			}

			$out .= $part;
		}

		return $out;
	}

	/**
	 * Whether the XML declaration at the start of $head (ASCII), if any, names an encoding countable_text() reads.
	 *
	 * @param string $head  The document's first characters.
	 * @param string $order '' for a byte encoding, LE or BE for UTF-16.
	 * @return bool
	 */
	private static function allowed_encoding( string $head, string $order ): bool {
		if ( 1 !== preg_match( '/^<\?xml[ \t\r\n]/', $head ) ) {
			return true;
		}

		$end  = strpos( $head, '?>' );
		$decl = false === $end ? '' : substr( $head, 0, $end );

		if ( '' === $decl ) {
			return false;
		}

		if ( ! str_contains( $decl, 'encoding' ) ) {
			return true;
		}

		if ( 1 !== preg_match( '/[ \t\r\n]encoding[ \t\r\n]*=[ \t\r\n]*(["\'])([A-Za-z][A-Za-z0-9._-]*)\1/', $decl, $m ) ) {
			return false;
		}

		$name = str_replace( [ '-', '_' ], '', strtolower( $m[2] ) );

		if ( '' !== $order ) {
			return in_array( $name, [ 'utf16', 'utf16' . strtolower( $order ) ], true );
		}

		return in_array( $name, [ 'utf8', 'usascii' ], true ) || 1 === preg_match( '/^(?:iso8859(?:[1-9]|1[0-6])|windows125[0-8])\z/', $name );
	}

	/**
	 * Whether the document's DOCTYPE has an internal subset or an external DTD, or cannot be read: a parser builds a node
	 * per entity reference such a document holds. Only the prolog is read, so DOCTYPE text in the content passes.
	 *
	 * @param string $xml As countable_text().
	 * @return bool
	 */
	private static function brings_entities( string $xml ): bool {
		$pos = str_starts_with( $xml, "\xEF\xBB\xBF" ) ? 3 : 0;

		while ( true ) {
			$pos  += strspn( $xml, " \t\r\n", $pos );
			$start = substr( $xml, $pos, 4 );

			if ( '<!--' === $start ) {
				$end = strpos( $xml, '-->', $pos + 4 );
				$pos = false === $end ? false : $end + 3;
			} elseif ( str_starts_with( $start, '<?' ) ) {
				$end = strpos( $xml, '?>', $pos + 2 );
				$pos = false === $end ? false : $end + 2;
			} else {
				break;
			}

			// Unclosed: the parser refuses it before any reference.
			if ( false === $pos ) {
				return false;
			}
		}

		return '<!DOCTYPE' === substr( $xml, $pos, 9 ) && 1 !== preg_match( '/\G<!DOCTYPE[ \t\r\n]++[^ \t\r\n<>\[\]"\']++[ \t\r\n]*+>/', $xml, $m, 0, $pos );
	}

	/**
	 * Whether the document has over MAX_NODES markup items or an element with over MAX_ATTRIBUTES attributes,
	 * read without a parser: CDATA, comment and instruction bodies are skipped, a quoted value is one attribute.
	 *
	 * @param string $xml XLIFF XML string.
	 * @return bool
	 */
	private static function over_markup( string $xml ): bool {
		$items = 0;
		$pos   = strpos( $xml, '<' );

		while ( false !== $pos ) {
			if ( ++$items > self::MAX_NODES ) {
				return true;
			}

			if ( false !== strpos( '!?/', $xml[ $pos + 1 ] ?? 'x' ) ) {
				foreach ( [ '<![CDATA[' => ']]>', '<!--' => '-->', '<?' => '?>', '<' => '>' ] as $open => $close ) {
					if ( 0 === substr_compare( $xml, $open, $pos, strlen( $open ) ) ) {
						$end = strpos( $xml, $close, $pos + strlen( $open ) );
						$pos = false === $end ? false : strpos( $xml, '<', $end + strlen( $close ) );

						continue 2;
					}
				}
			}

			$attrs = 0;
			$pos  += 1 + strcspn( $xml, '"\'>', $pos + 1 );

			while ( isset( $xml[ $pos ] ) && '>' !== $xml[ $pos ] ) {
				$end = strpos( $xml, $xml[ $pos ], $pos + 1 );

				if ( false === $end ) {
					return false;
				}

				if ( ++$attrs > self::MAX_ATTRIBUTES ) {
					return true;
				}

				$pos = $end + 1 + strcspn( $xml, '"\'>', $end + 1 );
			}

			$items += $attrs;

			if ( $items > self::MAX_NODES ) {
				return true;
			}

			$pos = isset( $xml[ $pos ] ) ? strpos( $xml, '<', $pos ) : false;
		}

		return false;
	}

	/**
	 * Count `<unit>` elements as getElementsByTagName( 'unit' ) does, streaming with XMLReader and the DOM load's libxml
	 * options, stopping at $stop_at. A parse error ends the count; without ext-xmlreader 0 (the DOM count decides).
	 *
	 * @param string $xml     XLIFF XML string.
	 * @param int    $stop_at Count at which to stop.
	 * @return int Units counted, at most $stop_at.
	 */
	private function count_units( string $xml, int $stop_at ): int {
		if ( ! class_exists( '\XMLReader' ) ) {
			return 0;
		}

		$previous = libxml_use_internal_errors( true );
		$count    = 0;

		try {
			$reader = \XMLReader::XML( $xml, null, LIBXML_NONET );

			if ( $reader instanceof \XMLReader ) {
				while ( $count < $stop_at && $reader->read() ) {
					if ( $reader->nodeType === \XMLReader::ELEMENT && $reader->localName === 'unit' ) {
						++$count;
					}
				}

				$reader->close();
			}
		} finally {
			// The DOM load reports its own errors only.
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}

		return $count;
	}

	/**
	 * The refusal of a document that can bring XML entities.
	 */
	private static function entity_refusal(): XliffFormatException {
		return new XliffFormatException( esc_html__( 'This XLIFF file uses a feature that is not allowed, so it was not imported.', 'perflocale' ) );
	}

	/**
	 * The refusal for an exceeded limit (REST 413).
	 *
	 * @param 'bytes'|'units'|'nodes' $limit Which limit was exceeded.
	 */
	private static function limit_refusal( string $limit ): XliffFormatException {
		if ( $limit === 'nodes' ) {
			$message = esc_html__( 'XLIFF import refused: the file has more XML elements or attributes than one import reads. Export fewer posts per file and import each file on its own.', 'perflocale' );
		} elseif ( $limit === 'bytes' ) {
			$message = sprintf(
				/* translators: %s: size limit, for example "32 MB" */
				esc_html__( 'XLIFF import refused: the file is larger than the %s limit. Export fewer posts per file and import each file on its own.', 'perflocale' ),
				size_format( self::MAX_BYTES )
			);
		} else {
			$message = sprintf(
				/* translators: %s: unit limit, for example "30,000" */
				esc_html__( 'XLIFF import refused: the file has more than %s translation units, the limit for one import. Export fewer posts per file and import each file on its own.', 'perflocale' ),
				number_format_i18n( self::MAX_UNITS )
			);
		}

		return new XliffFormatException( $message, 413 );
	}

	/**
	 * The target language slug: the export's stamp when present, else the one active language trgLang names (by slug or
	 * locale, ignoring case; an unstamped file of a deleted language thus reaches the one left with its locale).
	 *
	 * @param string $trg_lang trgLang attribute value.
	 * @param string $stamp    `pfl:target` attribute value, '' when absent.
	 * @return string Active language slug, or '' when none matches.
	 * @throws XliffFormatException When trgLang names several languages or not the stamped one, or the stamp no active one.
	 * @throws \RuntimeException    When no active language could be read (503).
	 */
	private function resolve_target( string $trg_lang, string $stamp ): string {
		$written  = trim( $trg_lang );
		$trg_lang = strtolower( $written );

		if ( $trg_lang === '' ) {
			return '';
		}

		$lang_repo = \PerfLocale\Plugin::get_instance()->get( 'lang_repo' );
		$active    = $lang_repo->get_active();

		// Every site has its default language: an empty list is a failed read, which proves nothing about the file.
		if ( [] === $active ) {
			throw new \RuntimeException( esc_html__( 'The server could not read the site languages, so the XLIFF file was not imported. Retry in a moment.', 'perflocale' ), 503 );
		}

		$named = [];
		$slugs = [];

		foreach ( $active as $lang ) {
			$slug    = (string) $lang->slug;
			$slugs[] = $slug;

			if ( strtolower( \PerfLocale\Helper::format_locale_as_bcp47( (string) $lang->locale ) ) === $trg_lang || strtolower( $slug ) === $trg_lang ) {
				$named[] = $slug;
			}
		}

		$shown = static fn( string $tag ): string => preg_match( '/^[A-Za-z0-9_@-]{1,40}$/', $tag ) ? $tag : '?';
		$stamp = strtolower( trim( $stamp ) );

		if ( '' !== $stamp ) {
			$stamped = array_values( array_filter( $slugs, static fn( string $slug ): bool => strtolower( $slug ) === $stamp ) );

			if ( [] === $stamped ) {
				throw new XliffFormatException(
					sprintf(
						/* translators: %s: language slug the file was exported for. */
						esc_html__( 'XLIFF import refused: this file was exported for the language %s, which is not active on this site. Activate it, or export the file again.', 'perflocale' ),
						esc_html( $shown( $stamp ) )
					)
				);
			}

			if ( ! in_array( $stamped[0], $named, true ) ) {
				throw new XliffFormatException(
					sprintf(
						/* translators: 1: language slug the file was exported for, 2: the file's trgLang value. */
						esc_html__( 'XLIFF import refused: this file was exported for the language %1$s, but its trgLang says %2$s. Import the file exported for the language you want, or set trgLang back, and import it again.', 'perflocale' ),
						esc_html( $shown( $stamp ) ),
						esc_html( $shown( $written ) )
					)
				);
			}

			return $stamped[0];
		}

		if ( count( $named ) > 1 ) {
			throw new XliffFormatException(
				sprintf(
					/* translators: 1: the file's trgLang value, 2: list of language slugs. */
					esc_html__( 'XLIFF import refused: the trgLang %1$s in this file matches more than one language on this site (%2$s). Export the file again from this site, so it names its language exactly, and import that file.', 'perflocale' ),
					esc_html( $shown( $written ) ),
					esc_html( wp_sprintf( '%l', $named ) )
				)
			);
		}

		return $named[0] ?? '';
	}
}
