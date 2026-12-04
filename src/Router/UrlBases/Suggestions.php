<?php
/**
 * URL bases suggestions.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Router\UrlBases;

use PerfLocale\Util\StateHash;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Suggested translated bases: a provider's gettext source read from each language's own file with core's parser, then
 * `perflocale/url_bases/suggestion`. Compile-only (the URL Bases tab, or a hooked value filter); nothing is stored.
 *
 * @phpstan-import-type Work from Compiler
 * @phpstan-import-type SuggestCell from Compiler
 * @phpstan-import-type Lang from Inputs
 * @phpstan-import-type Source from Registry
 * @phpstan-type Cell array{value: string, status: string, reason: string, detail: string, from: string, translation: string}
 *
 * @internal
 */
final class Suggestions {

	public const HOOK = 'perflocale/url_bases/suggestion';

	/**
	 * Object cache group, global: language files are network-wide and the key is the file's signature.
	 */
	public const GROUP = 'perflocale_ub_suggest';

	/**
	 * Longest answer parsed, in bytes (as CodeValues).
	 */
	private const MAX_ANSWER = 4096;

	/**
	 * Strings read this request: file signature => id => translation or false.
	 *
	 * @var array<string, array<string, string|false>>
	 */
	private static array $memo = [];

	/**
	 * Domain|locale pairs without a file, this request only: a pack installed later shows on the next render.
	 *
	 * @var array<string, true>
	 */
	private static array $absent = [];

	/**
	 * Cells by key and language.
	 *
	 * @var array<string, array<string, Cell>>
	 */
	private array $cells = [];

	/**
	 * Built-in cells a code answer replaced (restored when a callback switched sites).
	 *
	 * @var array<string, array<string, Cell>>
	 */
	private array $built = [];

	/**
	 * Language slug => group => locale without a file, for a source that applies.
	 *
	 * @var array<string, array<string, string>>
	 */
	private array $missing = [];

	/**
	 * Suggestions for one compile.
	 *
	 * @param Inputs $in Inputs.
	 */
	public function __construct( private readonly Inputs $in ) {
	}

	/**
	 * Built-in suggestions of every non-derived key with a source, in each active non-default language.
	 *
	 * A source applies only while the registered base is its msgid or its translation in the site's, the user's or a
	 * language's locale: WooCommerce stores its defaults translated in whatever locale its first request had.
	 *
	 * @param array<string, Work>                  $work    Keys with rules.
	 * @param array<string, array<string, string>> $derived Shop-derived values by key.
	 * @return void
	 */
	public function lookup( array $work, array $derived ): void {
		$todo = array_diff_key( array_intersect_key( $this->in->registry->sources(), $work ), $derived );

		if ( [] === $todo ) {
			return;
		}

		$langs = array_filter( $this->in->languages, static fn( array $l ): bool => $l['is_active'] && ! $l['is_default'] );
		$match = array_column( $this->in->languages, 'locale' );

		$match[] = function_exists( 'get_locale' ) ? get_locale() : '';
		$match[] = function_exists( 'get_user_locale' ) ? get_user_locale() : '';
		$match   = array_values( array_unique( array_filter( $match ) ) );
		$found   = [];

		foreach ( array_unique( array_merge( $match, array_column( $langs, 'locale' ) ) ) as $locale ) {
			foreach ( array_unique( array_column( $todo, 'domain' ) ) as $domain ) {
				$ids = [];

				foreach ( $todo as $src ) {
					if ( $src['domain'] === $domain ) {
						$ids[] = self::id( $src );
					}
				}

				$found[ $domain ][ $locale ] = 'en_US' === $locale ? [] : self::translations( $domain, $locale, $ids );
			}
		}

		foreach ( $todo as $key => $src ) {
			$base    = $work[ $key ]['base'];
			$applies = self::norm( $src['text'], 'en_US' ) === $base;

			foreach ( $match as $locale ) {
				$text    = self::text_in( $src, $locale, $found );
				$applies = $applies || ( is_string( $text ) && self::norm( $text, $locale ) === $base );
			}

			foreach ( $langs as $lang ) {
				$text = self::text_in( $src, $lang['locale'], $found );
				$cell = self::cell( '', '', '', '', 'translation', is_string( $text ) ? $text : '' );

				if ( null === $text && $applies ) {
					$this->missing[ $lang['slug'] ][ $work[ $key ]['desc']['grp'] ] = $lang['locale'];
				}

				if ( $applies && is_string( $text ) ) {
					[ $norm, $code ] = Validator::from_input( remove_accents( $text, $lang['locale'] ) );

					if ( null === $norm ) {
						$cell = self::cell( self::excerpt( $text ), 'refused', $code, '', 'translation', $text );
					} elseif ( '' !== $norm && $norm !== $base ) {
						$cell = self::cell( $norm, 'ok', '', '', 'translation', $text );
					}
				}

				$this->cells[ $key ][ $lang['slug'] ] = $cell;
			}
		}
	}

	/**
	 * Ask `perflocale/url_bases/suggestion` for one cell; runs inside CodeValues::sandbox() (locale, blog guard).
	 *
	 * @param string $key    Key.
	 * @param Work   $w      Work row.
	 * @param Lang   $lang   Language row.
	 * @param string $stored Typed value (norm form, '' none).
	 * @param int    $blog   Blog id.
	 * @return void
	 */
	public function ask( string $key, array $w, array $lang, string $stored, int $blog ): void {
		$slug  = $lang['slug'];
		$cell  = $this->cells[ $key ][ $slug ] ?? self::cell( '', '', '', '', 'translation', '' );
		$built = 'ok' === $cell['status'] ? rawurldecode( $cell['value'] ) : '';

		ob_start();

		try {
			$answer = self::filter(
				$built,
				[
					'key'         => $key,
					'kind'        => CodeValues::kind( $w['desc'] ),
					'object'      => $w['desc']['object'],
					'group'       => $w['desc']['grp'],
					'lang'        => $slug,
					'locale'      => $lang['locale'],
					'registered'  => rawurldecode( $w['base'] ),
					'stored'      => rawurldecode( $stored ),
					'source'      => $this->in->registry->sources()[ $key ] ?? null,
					'translation' => $cell['translation'],
					'blog_id'     => $blog,
				]
			);
		} catch ( \Throwable $e ) {
			$this->set( $key, $slug, self::cell( '', 'refused', 'code_error', self::excerpt( $e->getMessage() ), 'code', $cell['translation'] ) );

			return;
		} finally {
			ob_end_clean();
		}

		if ( null === $answer || $answer === $built ) {
			return;
		}

		if ( ! is_string( $answer ) ) {
			$this->set( $key, $slug, self::cell( '', 'refused', 'code_type', '', 'code', $cell['translation'] ) );

			return;
		}

		[ $norm, $code ] = strlen( $answer ) > self::MAX_ANSWER ? [ null, 'too_long' ] : Validator::from_input( remove_accents( $answer, $lang['locale'] ) );

		if ( null === $norm ) {
			$this->set( $key, $slug, self::cell( self::excerpt( $answer ), 'refused', $code, '', 'code', $cell['translation'] ) );

			return;
		}

		$ok = '' !== $norm && $norm !== $w['base'];

		$this->set( $key, $slug, self::cell( $ok ? $norm : '', $ok ? 'ok' : '', '', '', 'code', $cell['translation'] ) );
	}

	/**
	 * Run the filter; third-party callbacks may return any type.
	 *
	 * @param string               $suggestion Suggestion without code.
	 * @param array<string, mixed> $context    Context.
	 * @return mixed
	 */
	private static function filter( string $suggestion, array $context ): mixed {
		/**
		 * The suggested translated base for one key and language (URL Bases tab placeholder and Fill); runs only when
		 * PerfLocale compiles its URL bases, under that language's locale, never on a visitor request.
		 *
		 * @hook  perflocale/url_bases/suggestion
		 * @since 1.0.8.1
		 * @api
		 *
		 * @param string               $suggestion The suggestion from the plugin's translation, normalised ('' none).
		 * @param array<string, mixed> $context    key, kind, object, group, lang, locale, registered, stored, source,
		 *                                         translation, blog_id.
		 * @return string|null A suggestion ('' = none); null or $suggestion keeps it.
		 */
		return apply_filters( self::HOOK, $suggestion, $context ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- self::HOOK is perflocale/url_bases/suggestion.
	}

	/**
	 * Replace a cell with a code answer, keeping the built-in one.
	 *
	 * @param string $key  Key.
	 * @param string $slug Language slug.
	 * @param Cell   $cell Cell.
	 * @return void
	 */
	private function set( string $key, string $slug, array $cell ): void {
		$this->built[ $key ][ $slug ] ??= $this->cells[ $key ][ $slug ] ?? self::cell( '', '', '', '', 'translation', '' );
		$this->cells[ $key ][ $slug ]   = $cell;
	}

	/**
	 * A callback left another site current: every code answer of this compile is dropped.
	 *
	 * @return void
	 */
	public function drop_code(): void {
		foreach ( $this->built as $key => $by_lang ) {
			foreach ( $by_lang as $slug => $cell ) {
				$this->cells[ $key ][ $slug ] = $cell;
			}
		}

		$this->built = [];
	}

	/**
	 * The value filter's `suggestion`: offered so far (syntax only), decoded; '' none.
	 *
	 * @param string $key  Key.
	 * @param string $slug Language slug.
	 * @return string
	 */
	public function for_context( string $key, string $slug ): string {
		$cell = $this->cells[ $key ][ $slug ] ?? null;

		return null !== $cell && 'ok' === $cell['status'] ? rawurldecode( $cell['value'] ) : '';
	}

	/**
	 * Suggestions to validate: key => lang => value, cells in `$skip` left out.
	 *
	 * @param array<string, array<string, true>> $skip Cells with a typed value or a value set by code.
	 * @return array<string, array<string, string>>
	 */
	public function offered( array $skip ): array {
		$out = [];

		foreach ( $this->cells as $key => $by_lang ) {
			foreach ( $by_lang as $slug => $cell ) {
				if ( 'ok' === $cell['status'] && ! isset( $skip[ $key ][ $slug ] ) ) {
					$out[ $key ][ $slug ] = $cell['value'];
				}
			}
		}

		return $out;
	}

	/**
	 * Report rows (the URL Bases tab only): offered and refused cells, `$skip` left out.
	 *
	 * @param array<string, array<string, true>>                        $skip    Cells left out.
	 * @param array<string, array<string, array{0: string, 1: string}>> $refused Validation refusals: [ reason, detail ].
	 * @return array<string, array<string, SuggestCell>>
	 */
	public function report( array $skip, array $refused ): array {
		$out = [];

		foreach ( $this->cells as $key => $by_lang ) {
			foreach ( $by_lang as $slug => $cell ) {
				if ( '' === $cell['status'] || isset( $skip[ $key ][ $slug ] ) ) {
					continue;
				}

				$why = $refused[ $key ][ $slug ] ?? null;

				$out[ $key ][ $slug ] = [
					'value'  => $cell['value'],
					'status' => null !== $why ? 'refused' : $cell['status'],
					'reason' => null !== $why ? $why[0] : $cell['reason'],
					'detail' => null !== $why ? $why[1] : $cell['detail'],
					'from'   => $cell['from'],
				];
			}
		}

		return $out;
	}

	/**
	 * Languages whose file is missing for a source that applies: slug => group id => locale.
	 *
	 * @return array<string, array<string, string>>
	 */
	public function missing(): array {
		return $this->missing;
	}

	/**
	 * Translations of `$ids` (context\4text) in one domain's file for a locale: false for none, msgstr = msgid and empty
	 * included; null when the locale has no file.
	 *
	 * @param string       $domain Text domain.
	 * @param string       $locale Locale.
	 * @param list<string> $ids    Message ids.
	 * @return array<string, string|false>|null
	 */
	public static function translations( string $domain, string $locale, array $ids ): ?array {
		$pair = $domain . '|' . $locale;
		$file = isset( self::$absent[ $pair ] ) || 1 !== preg_match( '/^[A-Za-z0-9_@.-]{1,100}$/', $locale ) ? null : self::file( $domain, $locale );

		if ( null === $file ) {
			self::$absent[ $pair ] = true;

			return null;
		}

		$mtime = filemtime( $file );
		$size  = filesize( $file );

		if ( false === $mtime || false === $size ) {
			return null;
		}

		// A pack update rewrites the file: the signature changes, so no listener is needed.
		$sig  = $file . '|' . $mtime . '|' . $size;
		$ids  = array_values( array_unique( $ids ) );
		$memo = self::$memo[ $sig ] ?? [];
		$want = array_values( array_diff( $ids, array_keys( $memo ) ) );

		if ( [] !== $want ) {
			static $global = false;

			if ( ! $global && function_exists( 'wp_cache_add_global_groups' ) ) {
				wp_cache_add_global_groups( self::GROUP );
				$global = true;
			}

			$key   = 'ubs:' . StateHash::stored( $file, (string) $mtime, (string) $size, ...$want );
			$found = false;
			$hit   = wp_cache_get( $key, self::GROUP, false, $found );

			if ( true !== $found || ! is_array( $hit ) ) {
				$hit = self::parse( $file, $want );
				wp_cache_set( $key, $hit, self::GROUP, DAY_IN_SECONDS );
			}

			foreach ( $want as $id ) {
				$memo[ $id ] = is_string( $hit[ $id ] ?? null ) ? $hit[ $id ] : false;
			}

			self::$memo[ $sig ] = $memo;
		}

		$out = [];

		foreach ( $ids as $id ) {
			$out[ $id ] = $memo[ $id ] ?? false;
		}

		return $out;
	}

	/**
	 * The file core's loader would read: the registry's folder (core's own: WP_LANG_DIR/{locale}), `.l10n.php` (6.5+,
	 * format php) before `.mo`.
	 *
	 * @param string $domain Text domain.
	 * @param string $locale Locale.
	 * @return string|null
	 */
	private static function file( string $domain, string $locale ): ?string {
		if ( 'default' === $domain ) {
			$dir = defined( 'WP_LANG_DIR' ) ? (string) constant( 'WP_LANG_DIR' ) : '';
			$mo  = rtrim( $dir, '/' ) . '/' . $locale . '.mo';
		} else {
			$registry = $GLOBALS['wp_textdomain_registry'] ?? null;
			$dir      = is_object( $registry ) && method_exists( $registry, 'get' ) ? $registry->get( $domain, $locale ) : false;
			$dir      = is_string( $dir ) ? $dir : '';
			$mo       = rtrim( $dir, '/' ) . '/' . $domain . '-' . $locale . '.mo';
		}

		if ( '' === $dir ) {
			return null;
		}

		$files = [ $mo ];

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's own filter, read as its loader reads it.
		if ( class_exists( 'WP_Translation_File', false ) && 'mo' !== apply_filters( 'translation_file_format', 'php', $domain ) ) {
			array_unshift( $files, substr( $mo, 0, -3 ) . '.l10n.php' );
		}

		foreach ( $files as $file ) {
			if ( is_readable( $file ) ) {
				return $file;
			}
		}

		return null;
	}

	/**
	 * Parse a file in a private instance: loading it into the global controller would change this request's strings.
	 *
	 * @param string       $file File.
	 * @param list<string> $ids  Message ids.
	 * @return array<string, string|false>
	 */
	private static function parse( string $file, array $ids ): array {
		$out = array_fill_keys( $ids, false );

		try {
			if ( class_exists( 'WP_Translation_File', false ) ) {
				$parsed = \WP_Translation_File::create( $file );

				if ( false !== $parsed ) {
					foreach ( $ids as $id ) {
						$out[ $id ] = self::usable( $id, $parsed->translate( $id ) );
					}
				}
			} elseif ( class_exists( 'MO', false ) ) {
				$mo = new \MO();

				foreach ( $mo->import_from_file( $file ) ? $ids : [] as $id ) {
					$entry      = $mo->entries[ $id ] ?? null;
					$list       = is_object( $entry ) && isset( $entry->translations ) && is_array( $entry->translations ) ? $entry->translations : [];
					$out[ $id ] = self::usable( $id, $list[0] ?? false );
				}
			}
		} catch ( \Throwable $e ) {
			return array_fill_keys( $ids, false );
		}

		return $out;
	}

	/**
	 * A translation, or false for none: not text, empty, or equal to its msgid.
	 *
	 * @param string $id Message id.
	 * @param mixed  $text Translation as parsed.
	 * @return string|false
	 */
	private static function usable( string $id, mixed $text ): string|false {
		$text = is_string( $text ) ? explode( "\0", $text )[0] : '';
		$pos  = strrpos( $id, "\4" );

		return '' !== $text && $text !== ( false === $pos ? $id : substr( $id, $pos + 1 ) ) ? $text : false;
	}

	/**
	 * Message id: context\4text, as gettext stores it.
	 *
	 * @param Source $src Source.
	 * @return string
	 */
	private static function id( array $src ): string {
		return '' !== $src['context'] ? $src['context'] . "\4" . $src['text'] : $src['text'];
	}

	/**
	 * A source's text in a locale: the msgid in en_US, the translation, false for none, null without a file.
	 *
	 * @param Source                                                         $src    Source.
	 * @param string                                                         $locale Locale.
	 * @param array<string, array<string, array<string, string|false>|null>> $found  Domain => locale => translations.
	 * @return string|false|null
	 */
	private static function text_in( array $src, string $locale, array $found ): string|false|null {
		if ( 'en_US' === $locale ) {
			return $src['text'];
		}

		$tr = $found[ $src['domain'] ][ $locale ] ?? null;

		return null === $tr ? null : ( $tr[ self::id( $src ) ] ?? false );
	}

	/**
	 * A text in norm form as a value from code is parsed (accents of its locale), or null.
	 *
	 * @param string $text   Text.
	 * @param string $locale Locale.
	 * @return string|null
	 */
	private static function norm( string $text, string $locale ): ?string {
		return Validator::from_input( remove_accents( $text, $locale ) )[0];
	}

	/**
	 * A cell.
	 *
	 * @param string $value       Value (norm form; the text as found when it did not parse).
	 * @param string $status      ok, refused, or '' (none).
	 * @param string $reason      Reason code.
	 * @param string $detail      Detail.
	 * @param string $from        translation or code.
	 * @param string $translation Text found in the file.
	 * @return Cell
	 */
	private static function cell( string $value, string $status, string $reason, string $detail, string $from, string $translation ): array {
		return [
			'value'       => $value,
			'status'      => $status,
			'reason'      => $reason,
			'detail'      => $detail,
			'from'        => $from,
			'translation' => $translation,
		];
	}

	/**
	 * At most 200 characters, without control characters (the screen shows it).
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function excerpt( string $text ): string {
		return mb_substr( (string) preg_replace( '/[\x00-\x1f\x7f]+/', ' ', $text ), 0, 200, 'UTF-8' );
	}
}
