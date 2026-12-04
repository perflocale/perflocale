<?php
/**
 * The one set of rules for a language slug someone types or derives: the Languages screen, REST, WP-CLI and import.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Database\Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Normalize, derive from a locale, and check for clashes; never transliterates. Loaded on writes only.
 *
 * @since 1.0.8.1
 */
final class LanguageSlugInput {

	/**
	 * Longest input read, in bytes, before any processing.
	 */
	public const MAX_BYTES = 64;

	/**
	 * The bundled Add Language entries, read once.
	 *
	 * @var array<int, mixed>|null
	 */
	private static ?array $presets = null;

	/**
	 * Words WordPress itself uses as the first part of an address.
	 */
	private const RESERVED = [ 'wp', 'feed', 'page', 'embed', 'amp', 'comments', 'search', 'author', 'category', 'tag', 'attachment', 'trackback', 'type', 'rss', 'rss2', 'atom', 'rdf', 'sitemap' ];

	/**
	 * A typed slug as stored, or why it cannot be.
	 *
	 * Error codes: too_long, control, chars, non_ascii, empty, shape. The slug is '' on an error.
	 *
	 * @param string $raw Unslashed input, unsanitized.
	 * @return array{slug: string, error: string}
	 */
	public static function normalize( string $raw ): array {
		if ( strlen( $raw ) > self::MAX_BYTES ) {
			return self::out( '', 'too_long' );
		}

		// Controls (NUL, C0, C1, DEL, line/paragraph separators) and broken UTF-8 are refused, never cleaned.
		// Utf8::valid(), not mb_check_encoding(): WordPress does not require mbstring.
		if ( ! \PerfLocale\Util\Utf8::valid( $raw ) || 1 === preg_match( '/[\p{Cc}\x{2028}\x{2029}]/u', $raw ) ) {
			return self::out( '', 'control' );
		}

		// Invisible format characters (zero-width, bidi controls, BOM, soft hyphen) are dropped.
		$s = (string) preg_replace( '/[\p{Cf}\x{034F}]/u', '', $raw );

		if ( class_exists( '\\Normalizer' ) ) {
			$n = \Normalizer::normalize( $s, \Normalizer::FORM_KC );
			$s = is_string( $n ) ? $n : '';
		}

		$s = (string) preg_replace( '/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $s );
		$s = (string) preg_replace( '/[_\s\p{Z}]+/u', '-', strtolower( $s ) );
		$s = (string) preg_replace( '/-{2,}/', '-', $s );

		if ( 1 === preg_match( '/[\/?#%.\\\\]/', $s ) ) {
			return self::out( '', 'chars' );
		}

		if ( 1 === preg_match( '/[^\x21-\x7E]/', $s ) ) {
			return self::out( '', 'non_ascii' );
		}

		if ( '' === $s ) {
			return self::out( '', 'empty' );
		}

		return 1 === preg_match( LanguageRepository::SLUG_PATTERN, $s ) ? self::out( $s, '' ) : self::out( '', 'shape' );
	}

	/**
	 * The slug for a WordPress locale: the bundled language's own, else language-region (pt_BR: pt-br), else the language.
	 *
	 * @param string $locale WordPress locale.
	 * @return string '' when nothing valid derives.
	 */
	public static function from_locale( string $locale ): string {
		$locale = trim( $locale );

		if ( 1 !== preg_match( '/^[A-Za-z]{2,3}(?:_[A-Za-z0-9]+){0,2}$/', $locale ) ) {
			return '';
		}

		foreach ( self::presets() as $p ) {
			if ( is_array( $p ) && is_string( $p['slug'] ?? null ) && 0 === strcasecmp( \PerfLocale\Util\Scalar::str( $p['locale'] ?? '' ), $locale ) ) {
				$own = self::normalize( $p['slug'] );

				if ( '' === $own['error'] && $own['slug'] === $p['slug'] ) {
					return $own['slug'];
				}
			}
		}

		$parts = explode( '_', strtolower( $locale ) );

		foreach ( [ $parts[0] . ( isset( $parts[1] ) ? '-' . $parts[1] : '' ), $parts[0] ] as $candidate ) {
			if ( 1 === preg_match( LanguageRepository::SLUG_PATTERN, $candidate ) ) {
				return $candidate;
			}
		}

		return '';
	}

	/**
	 * The slug an Add Language preset fills in: its own when valid, else the one its locale derives.
	 *
	 * @param array<mixed> $preset A quick-select entry.
	 * @return string
	 */
	public static function for_preset( array $preset ): string {
		$own = self::normalize( is_string( $preset['slug'] ?? null ) ? $preset['slug'] : '' );

		return '' === $own['error'] ? $own['slug'] : self::from_locale( is_string( $preset['locale'] ?? null ) ? $preset['locale'] : '' );
	}

	/**
	 * Locale => slug for the Add Language form script: the bundled languages and the installed WordPress locales.
	 *
	 * @return array<string, string>
	 */
	public static function locale_map(): array {
		$locales = array_merge( array_map( static fn( $p ): string => is_array( $p ) && is_string( $p['locale'] ?? null ) ? $p['locale'] : '', self::presets() ), function_exists( 'get_available_languages' ) ? get_available_languages() : [] );
		$out     = [];

		foreach ( array_unique( array_filter( $locales ) ) as $locale ) {
			$slug = self::from_locale( (string) $locale );

			if ( '' !== $slug ) {
				$out[ (string) $locale ] = $slug;
			}
		}

		return $out;
	}

	/**
	 * Why a valid slug cannot be saved for a language: another language, a WordPress address word, a page, post or term.
	 *
	 * @param string             $slug      Normalized slug.
	 * @param int                $except_id The language being edited (0 on add).
	 * @param LanguageRepository $repo      Languages.
	 * @return array{0: string, 1: string} [ duplicate|reserved|content|lookup, message ], or [ '', '' ] when free.
	 */
	public static function clash( string $slug, int $except_id, LanguageRepository $repo ): array {
		$other = $repo->find_by_slug( $slug );

		if ( is_object( $other ) && \PerfLocale\Util\Scalar::int( \PerfLocale\Util\Scalar::prop( $other, 'id' ) ) !== $except_id ) {
			return [ 'duplicate', self::duplicate_text( $slug, \PerfLocale\Util\Scalar::str( \PerfLocale\Util\Scalar::prop( $other, 'name' ) ) ) ];
		}

		if ( in_array( $slug, self::reserved(), true ) ) {
			/* translators: %s: language slug. */
			return [ 'reserved', sprintf( __( 'The slug %1$s cannot be used: WordPress already uses /%1$s/ in its own addresses.', 'perflocale' ), $slug ) ];
		}

		$held = self::content_at( $slug );

		if ( null === $held ) {
			/* translators: %s: language slug. */
			return [ 'lookup', sprintf( __( 'The slug %s could not be checked against the pages, posts and terms of this site just now, so nothing was saved. Try again.', 'perflocale' ), $slug ) ];
		}

		if ( 'post' === $held['kind'] ) {
			$type = get_post_type_object( $held['type'] );

			/* translators: 1: language slug, 2: post type name such as Page, 3: post title. */
			return [ 'content', sprintf( __( 'The slug %1$s cannot be used: /%1$s/ is the address of the %2$s "%3$s".', 'perflocale' ), $slug, $type ? strtolower( \PerfLocale\Util\Scalar::str( $type->labels->singular_name ) ) : $held['type'], $held['name'] ) ];
		}

		if ( 'term' === $held['kind'] ) {
			$tax = get_taxonomy( $held['type'] );

			/* translators: 1: language slug, 2: taxonomy name such as Category, 3: term name. */
			return [ 'content', sprintf( __( 'The slug %1$s cannot be used: the %2$s "%3$s" already has it.', 'perflocale' ), $slug, $tax ? strtolower( \PerfLocale\Util\Scalar::str( $tax->labels->singular_name ) ) : $held['type'], $held['name'] ) ];
		}

		return [ '', '' ];
	}

	/**
	 * The top-level page or post, else the top-level term (registered taxonomy), that has this slug, read directly:
	 * get_terms() runs the language filters, which hide another language's terms, and turns a failed read into a result.
	 * No ORDER BY or join: each read uses its slug or term id index, so a locking read locks only that slug's rows and gap.
	 *
	 * @param string $slug   Slug.
	 * @param bool   $locked A locking read (inside a transaction): a new row with this slug waits for COMMIT.
	 * @return array{kind: string, type: string, name: string}|null Kind 'post', 'term' or '' (none); null when a read failed.
	 */
	public static function content_at( string $slug, bool $locked = false ): ?array {
		$wpdb = \PerfLocale\Admin\Typed::wpdb();
		$lock = $locked ? \PerfLocale\Database\ConnectionGuard::lock_suffix() : '';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared in place ($in is %s placeholders); the lock suffix is a literal; past any cache.
		$post = $wpdb->get_row( $wpdb->prepare( "SELECT ID, post_type, post_title FROM %i WHERE post_name = %s AND post_parent = 0 AND post_type IN ('page', 'post') AND post_status <> 'trash' LIMIT 1" . $lock, $wpdb->posts, $slug ) );

		if ( self::failed( $wpdb ) ) {
			return null;
		}

		if ( is_object( $post ) ) {
			return self::held( 'post', \PerfLocale\Util\Scalar::prop( $post, 'post_type' ), \PerfLocale\Util\Scalar::prop( $post, 'post_title' ) );
		}

		$taxonomies = function_exists( 'get_taxonomies' ) ? array_values( array_filter( get_taxonomies(), 'is_string' ) ) : [];

		if ( [] === $taxonomies ) {
			return self::held( '', '', '' );
		}

		// Two reads, each on its own index (slug, then term_id_taxonomy): a join plan could scan and lock every term_taxonomy row.
		$terms = $wpdb->get_results( $wpdb->prepare( 'SELECT term_id, name FROM %i WHERE slug = %s' . $lock, $wpdb->terms, $slug ) );

		if ( self::failed( $wpdb ) ) {
			return null;
		}

		$names = [];

		foreach ( is_array( $terms ) ? $terms : [] as $t ) {
			$names[ \PerfLocale\Util\Scalar::int( \PerfLocale\Util\Scalar::prop( $t, 'term_id' ) ) ] = \PerfLocale\Util\Scalar::prop( $t, 'name' );
		}

		unset( $names[0] );

		if ( [] === $names ) {
			return self::held( '', '', '' );
		}

		$ids  = implode( ', ', array_fill( 0, count( $names ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT term_id, taxonomy, parent FROM %i WHERE term_id IN ($ids)" . $lock, $wpdb->term_taxonomy, ...array_keys( $names ) ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( self::failed( $wpdb ) ) {
			return null;
		}

		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$tax = \PerfLocale\Util\Scalar::str( \PerfLocale\Util\Scalar::prop( $row, 'taxonomy' ) );

			if ( 0 === \PerfLocale\Util\Scalar::int( \PerfLocale\Util\Scalar::prop( $row, 'parent' ) ) && in_array( $tax, $taxonomies, true ) ) {
				return self::held( 'term', $tax, $names[ \PerfLocale\Util\Scalar::int( \PerfLocale\Util\Scalar::prop( $row, 'term_id' ) ) ] ?? '' );
			}
		}

		return self::held( '', '', '' );
	}

	/**
	 * Whether the last query failed (read after each one: the next query clears it).
	 *
	 * @param \wpdb $wpdb Database.
	 * @return bool
	 * @phpstan-impure
	 */
	private static function failed( \wpdb $wpdb ): bool {
		return '' !== $wpdb->last_error;
	}

	/**
	 * The result shape of content_at().
	 *
	 * @param string $kind 'post', 'term' or ''.
	 * @param mixed  $type Post type or taxonomy.
	 * @param mixed  $name Title or term name.
	 * @return array{kind: string, type: string, name: string}
	 */
	private static function held( string $kind, $type, $name ): array {
		return [
			'kind' => $kind,
			'type' => \PerfLocale\Util\Scalar::str( $type ),
			'name' => \PerfLocale\Util\Scalar::str( $name ),
		];
	}

	/**
	 * The refusal for a slug another language uses, naming that language.
	 *
	 * @param string $slug Slug.
	 * @param string $name The language that has it ('' falls back to the slug).
	 * @return string
	 */
	public static function duplicate_text( string $slug, string $name ): string {
		/* translators: 1: language slug, 2: language name. */
		return sprintf( __( 'The slug %1$s is already used by %2$s. Each language needs its own slug.', 'perflocale' ), $slug, '' !== $name ? $name : $slug );
	}

	/**
	 * The refusal for a slug that fails normalize(): the slug the locale derives, else the rule.
	 *
	 * @param string $locale The locale picked on the form.
	 * @return string
	 */
	public static function refusal( string $locale ): string {
		$derived = self::from_locale( $locale );

		if ( '' !== $derived ) {
			/* translators: %s: a language slug derived from the chosen locale, e.g. pt-br. */
			return sprintf( __( 'This slug cannot be used in addresses. Use %s (from the language you picked).', 'perflocale' ), $derived );
		}

		/* translators: %1$s and %2$s: example slugs */
		return sprintf( __( 'This slug cannot be used in URLs, so nothing was saved. Use two or three lowercase letters, optionally followed by a hyphen and two or three more - for example %1$s or %2$s.', 'perflocale' ), 'de', 'pt-br' );
	}

	/**
	 * Words reserved at the root of this site: the list above, the REST prefix, the rewrite, category, tag and WooCommerce bases.
	 *
	 * @return array<int, string>
	 */
	public static function reserved(): array {
		global $wp_rewrite;

		$out = self::RESERVED;

		if ( function_exists( 'rest_get_url_prefix' ) ) {
			$out[] = (string) rest_get_url_prefix();
		}

		if ( $wp_rewrite instanceof \WP_Rewrite ) {
			foreach ( [ 'author_base', 'search_base', 'comments_base', 'pagination_base', 'comments_pagination_base', 'feed_base' ] as $prop ) {
				$out[] = \PerfLocale\Util\Scalar::str( $wp_rewrite->$prop );
			}
		}

		foreach ( [ 'category_base', 'tag_base' ] as $opt ) {
			$out[] = \PerfLocale\Util\Scalar::str( get_option( $opt, '' ) );
		}

		$wc = get_option( 'woocommerce_permalinks', null );

		if ( is_array( $wc ) || class_exists( 'WooCommerce', false ) ) {
			$out = array_merge( $out, [ 'product', 'product-category', 'product-tag', 'shop' ] );
		}

		if ( is_array( $wc ) ) {
			foreach ( [ 'product_base', 'category_base', 'tag_base', 'attribute_base' ] as $key ) {
				$out[] = \PerfLocale\Util\Scalar::str( $wc[ $key ] ?? '' );
			}
		}

		$first = static fn( string $base ): string => strtolower( explode( '/', trim( $base, '/' ) )[0] );

		return array_values( array_unique( array_filter( array_map( $first, $out ) ) ) );
	}

	/**
	 * The bundled Add Language entries (data/languages.php).
	 *
	 * @return array<int, mixed>
	 */
	private static function presets(): array {
		if ( null === self::$presets ) {
			$file          = dirname( __DIR__, 3 ) . '/data/languages.php';
			$loaded        = is_file( $file ) ? require $file : [];
			self::$presets = is_array( $loaded ) ? array_values( $loaded ) : [];
		}

		return self::$presets;
	}

	/**
	 * Result shape.
	 *
	 * @param string $slug  Slug.
	 * @param string $error Error code.
	 * @return array{slug: string, error: string}
	 */
	private static function out( string $slug, string $error ): array {
		return [
			'slug'  => $slug,
			'error' => $error,
		];
	}
}
