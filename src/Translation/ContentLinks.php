<?php
/**
 * Points links in a translation's content at the linked post's published translation.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation;

use PerfLocale\Resync\MarkupRemoval;
use PerfLocale\Util\BlockGrammar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Write-time only (setting `content_link_mapping`): `<a href>` values and navigation-link/submenu `url` + `id`. Skips
 * "Do not translate" subtrees and an href the nearest block's own JSON holds. Cold: loaded by a writer on its write.
 *
 * @since 1.0.8.3
 * @internal
 */
final class ContentLinks {

	/** The navigation blocks whose `url` and `id` are mapped. */
	public const NAV_BLOCKS = [ 'core/navigation-link', 'core/navigation-submenu' ];

	/** Attribute JSON depth read for the "block JSON holds the URL" rule. */
	private const JSON_DEPTH = 8;

	/**
	 * Maps the links of one translation write.
	 *
	 * @param string $content        Content about to be written.
	 * @param int    $source_id      Source post ID.
	 * @param string $target_lang    Target language slug.
	 * @param int    $translation_id Translation post ID (0 before an insert).
	 * @param string $writer         'mt', 'xliff' or 'navigation' (the `$writer` of the hooks).
	 * @return array{content: string, mapped: array<int, int>, not_mapped: array<int, string>, failed: bool}
	 */
	public static function map( string $content, int $source_id, string $target_lang, int $translation_id, string $writer ): array {
		$none = [
			'content'    => $content,
			'mapped'     => [],
			'not_mapped' => [],
			'failed'     => false,
		];

		if ( ! str_contains( $content, 'href' ) && ! str_contains( $content, 'wp:navigation-' ) ) {
			return $none;
		}

		/**
		 * Whether links in this translation write are mapped. Only `false` turns it off.
		 *
		 * @hook perflocale/content_links/enabled
		 * @since 1.0.8.3
		 * @param bool   $enabled        True.
		 * @param string $post_type      Source post type.
		 * @param int    $source_id      Source post ID.
		 * @param string $target_lang    Target language slug.
		 * @param string $writer         'mt' (machine translation), 'xliff' (XLIFF import), 'navigation' (either, on a
		 *                               wp_navigation post) or 'resync' (Content ReSync compare; nothing is written).
		 * @param int    $translation_id Translation post ID (0 before an insert).
		 */
		if ( false === apply_filters( 'perflocale/content_links/enabled', true, (string) get_post_type( $source_id ), $source_id, $target_lang, $writer, $translation_id ) ) {
			return $none;
		}

		$found = self::collect( $content );

		if ( null === $found || ( [] === $found['tags'] && [] === $found['nav'] ) ) {
			return $none;
		}

		$resolver = new ContentLinkResolver( $source_id, $target_lang );
		$links    = [];

		foreach ( $found['tags'] as $i => $tag ) {
			$parts = $resolver->parts( $tag['raw'] );

			if ( null !== $parts ) {
				$links[ 'a' . $i ] = [ 'parts' => $parts ];
			}
		}

		foreach ( $found['nav'] as $i => $nav ) {
			$parts = $resolver->parts( $nav['url'] );

			if ( null !== $parts ) {
				$links[ 'n' . $i ] = [
					'parts' => $parts,
					'id'    => $nav['id'],
					'join'  => false,
				];
			}
		}

		$hits = $resolver->resolve( $links );

		if ( $resolver->failed ) {
			return [ 'failed' => true ] + $none;
		}

		$mapped = [];
		$missed = [];
		$sets   = [];
		$splice = [];

		foreach ( $hits as $key => $hit ) {
			if ( isset( $hit['reason'] ) ) {
				$missed[ $hit['linked'] ] ??= $hit['reason'];
				continue;
			}

			$i    = (int) substr( $key, 1 );
			$html = 'a' === $key[0];
			$raw  = $html ? $found['tags'][ $i ]['raw'] : $found['nav'][ $i ]['url'];

			// The stored href is core's esc_url() of the value: it must read back as the same URL.
			if ( $html && MarkupRemoval::url_target( esc_url( $hit['url'] ) ) !== $hit['url'] ) {
				continue;
			}

			/**
			 * A mapped link's new URL. Return false to keep the link as it is; any other value but the given URL is ignored.
			 *
			 * @hook perflocale/content_links/map_url
			 * @since 1.0.8.3
			 * @param string|false $url      The translation's URL, query and fragment kept.
			 * @param string $original       The link as stored.
			 * @param int    $target_id      Translation the URL points to.
			 * @param string $target_lang    Target language slug.
			 * @param int    $source_id      Source post ID of the content.
			 * @param int    $translation_id Translation post ID being written (0 before an insert).
			 * @param string $writer         'mt', 'xliff', 'navigation' or 'resync' (Content ReSync compare; nothing is written).
			 */
			$filtered = apply_filters( 'perflocale/content_links/map_url', $hit['url'], $raw, $hit['target'], $target_lang, $source_id, $translation_id, $writer );

			if ( false === $filtered ) {
				$missed[ $hit['linked'] ] ??= 'filtered';
				continue;
			}

			$mapped[ $hit['linked'] ] = $hit['target'];

			if ( $html ) {
				$sets[ $i ] = $hit['url'];
				continue;
			}

			$nav      = $found['nav'][ $i ];
			$splice[] = [ $nav['url_span'][0], $nav['url_span'][1], self::json_string( $hit['url'] ) ];

			if ( null !== $nav['id_span'] ) {
				$splice[] = [ $nav['id_span'][0], $nav['id_span'][1], (string) $hit['target'] ];
			}
		}

		$missed = array_diff_key( $missed, $mapped );

		if ( [] === $mapped ) {
			return [ 'not_mapped' => $missed ] + $none;
		}

		usort( $splice, static fn( array $a, array $b ): int => $b[0] <=> $a[0] );

		foreach ( $splice as [ $start, $end, $bytes ] ) {
			$content = substr( $content, 0, $start ) . $bytes . substr( $content, $end );
		}

		if ( [] !== $sets ) {
			$processor = new \WP_HTML_Tag_Processor( $content );
			$n         = -1;

			while ( $processor->next_tag( [ 'tag_name' => 'a' ] ) ) {
				++$n;

				if ( isset( $sets[ $n ] ) ) {
					$processor->set_attribute( 'href', $sets[ $n ] );
				}
			}

			$content = $processor->get_updated_html();
		}

		return [
			'content'    => $content,
			'mapped'     => $mapped,
			'not_mapped' => $missed,
			'failed'     => false,
		];
	}

	/**
	 * What a translation write of these documents' links stores, for Content ReSync's compare (read side only): `href`
	 * decoded source href => decoded stored href; `url` navigation url => mapped url; `id` linked => target ID. Empty when
	 * nothing maps or the read failed.
	 *
	 * @param array<int, string> $contents       The pair's base and new source contents.
	 * @param int                $source_id      Source post ID.
	 * @param string             $target_lang    Target language slug.
	 * @param int                $translation_id Translation post ID.
	 * @return array{href?: array<string, string>, url?: array<string, string>, id?: array<int, int>}
	 * @phpstan-param list<string> $contents
	 */
	public static function table( array $contents, int $source_id, string $target_lang, int $translation_id ): array {
		/** This filter is documented in src/Translation/ContentLinks.php */
		if ( false === apply_filters( 'perflocale/content_links/enabled', true, (string) get_post_type( $source_id ), $source_id, $target_lang, 'resync', $translation_id ) ) {
			return [];
		}

		$resolver = new ContentLinkResolver( $source_id, $target_lang );
		$links    = [];
		$raws     = [];

		foreach ( $contents as $c => $content ) {
			$found = self::collect( $content );

			foreach ( null === $found ? [] : $found['tags'] as $i => $tag ) {
				$parts = $resolver->parts( $tag['raw'] );

				if ( null !== $parts ) {
					$links[ "a{$c}_{$i}" ] = [ 'parts' => $parts ];
					$raws[ "a{$c}_{$i}" ]  = $tag['raw'];
				}
			}

			foreach ( null === $found ? [] : $found['nav'] as $i => $nav ) {
				$parts = $resolver->parts( $nav['url'] );

				if ( null !== $parts ) {
					$links[ "n{$c}_{$i}" ] = [
						'parts' => $parts,
						'id'    => $nav['id'],
						'join'  => false,
					];
					$raws[ "n{$c}_{$i}" ]  = $nav['url'];
				}
			}
		}

		$table = [];

		foreach ( $resolver->resolve( $links ) as $key => $hit ) {
			if ( ! isset( $hit['url'] ) ) {
				continue;
			}

			$raw  = $raws[ $key ];
			$html = 'a' === $key[0];

			if ( ( $html && MarkupRemoval::url_target( esc_url( $hit['url'] ) ) !== $hit['url'] )
				/** This filter is documented in src/Translation/ContentLinks.php */
				|| false === apply_filters( 'perflocale/content_links/map_url', $hit['url'], $raw, $hit['target'], $target_lang, $source_id, $translation_id, 'resync' )
			) {
				continue;
			}

			if ( $html ) {
				$table['href'][ html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ] = html_entity_decode( esc_url( $hit['url'] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				continue;
			}

			$table['url'][ $raw ]          = $hit['url'];
			$table['id'][ $hit['linked'] ] = $hit['target'];
		}

		return $table;
	}

	/**
	 * Fires the `mapped` and `not_mapped` actions after a successful write (each only when its list is not empty).
	 *
	 * @param int                $translation_id Translation post ID.
	 * @param int                $source_id      Source post ID.
	 * @param string             $target_lang    Target language slug.
	 * @param array<int, int>    $mapped         Linked post ID => translation ID.
	 * @param array<int, string> $not_mapped     Linked post ID => reason.
	 * @param string             $writer         'mt', 'xliff' or 'navigation'.
	 * @return void
	 */
	public static function written( int $translation_id, int $source_id, string $target_lang, array $mapped, array $not_mapped, string $writer ): void {
		if ( [] !== $mapped ) {
			self::mapped( $translation_id, $source_id, $target_lang, $mapped, $writer );
		}

		if ( [] === $not_mapped ) {
			return;
		}

		/**
		 * Fires after a translation write that left at least one link to this site's posts as it was.
		 *
		 * @hook perflocale/content_links/not_mapped
		 * @since 1.0.8.3
		 * @param int                $translation_id Translation post ID written.
		 * @param int                $source_id      Source post ID.
		 * @param string             $target_lang    Target language slug.
		 * @param array<int, string> $not_mapped     Linked post ID => why: 'no_translation', 'not_published', 'filtered'
		 *                                           (map_url returned false) or 'other_language' (it links to a third language).
		 * @param string             $writer         'mt', 'xliff' or 'navigation'.
		 */
		do_action( 'perflocale/content_links/not_mapped', $translation_id, $source_id, $target_lang, $not_mapped, $writer );
	}

	/**
	 * Fires the `mapped` action.
	 *
	 * @param int             $translation_id Translation post ID.
	 * @param int             $source_id      Source post ID.
	 * @param string          $target_lang    Target language slug.
	 * @param array<int, int> $mapped         Linked post ID => translation ID.
	 * @param string          $writer         'mt', 'xliff' or 'navigation'.
	 * @return void
	 */
	private static function mapped( int $translation_id, int $source_id, string $target_lang, array $mapped, string $writer ): void {
		/**
		 * Fires after a translation write that changed at least one link to point at a translation.
		 *
		 * @hook perflocale/content_links/mapped
		 * @since 1.0.8.3
		 * @param int             $translation_id Translation post ID written.
		 * @param int             $source_id      Source post ID.
		 * @param string          $target_lang    Target language slug.
		 * @param array<int, int> $mapped         Linked post ID => the translation its links now point to.
		 * @param string          $writer         'mt' (machine translation), 'xliff' (XLIFF import) or 'navigation' (either,
		 *                                        on a wp_navigation post).
		 */
		do_action( 'perflocale/content_links/mapped', $translation_id, $source_id, $target_lang, $mapped, $writer );
	}

	/**
	 * The warning a writer shows when the link lookup failed.
	 *
	 * @return string
	 */
	public static function failed_message(): string {
		return __( 'Links were not updated: the site\'s database did not answer. The next translation update tries again.', 'perflocale' );
	}

	/**
	 * The `<a href>` tags and navigation items of a content that may be mapped; null when it cannot be read.
	 *
	 * @param string $content Content.
	 * @return array{tags: array<int, array{raw: string}>, nav: array<int, array{url: string, id: int, url_span: array{int, int}, id_span: array{int, int}|null}>}|null Tag keys are `<a>` indexes.
	 */
	public static function collect( string $content ): ?array {
		// The raw href is read from a private property: without it no link is mapped and the write goes on.
		if ( ! class_exists( \WP_HTML_Tag_Processor::class ) || ! property_exists( \WP_HTML_Tag_Processor::class, 'attributes' ) ) {
			return null;
		}

		$blocks = BlockGrammar::may_hold( $content ) ? BlockGrammar::tokens( $content ) : [];

		if ( null === $blocks ) {
			return null;
		}

		$blocks = array_values( array_filter( $blocks, static fn( array $t ): bool => $t['consumed'] ) );
		$nav    = [];

		// Navigation items outside "Do not translate" subtrees.
		$stack = [];

		foreach ( $blocks as $t ) {
			if ( BlockGrammar::CLOSER === $t['kind'] ) {
				array_pop( $stack );
				continue;
			}

			$frozen = ( [] !== $stack && end( $stack ) ) || ! empty( $t['attrs'][ BlockSkipFilter::SKIP_ATTRIBUTE ] );

			if ( ! $frozen && in_array( $t['name'], self::NAV_BLOCKS, true ) && null !== $t['json'] && is_array( $t['attrs'] ) ) {
				$item = self::nav_item( $content, $t['json'], $t['attrs'] );

				if ( null !== $item ) {
					$nav[] = $item;
				}
			}

			if ( BlockGrammar::OPENER === $t['kind'] ) {
				$stack[] = $frozen;
			}
		}

		$tags      = [];
		$processor = new \WP_HTML_Tag_Processor( $content );
		$read      = new \ReflectionProperty( \WP_HTML_Tag_Processor::class, 'attributes' );
		$n         = -1;
		$b         = 0;
		$open      = [];
		$count     = count( $blocks );

		while ( $processor->next_tag( [ 'tag_name' => 'a' ] ) ) {
			++$n;
			$attrs = $read->getValue( $processor );
			$token = is_array( $attrs ) ? ( $attrs['href'] ?? null ) : null;

			if ( ! is_object( $token ) || ! empty( $token->is_true ) || ! is_int( $token->value_starts_at ?? null ) || ! is_int( $token->value_length ?? null ) ) {
				continue;
			}

			$at = $token->value_starts_at;

			// Blocks open at this offset (delimiters are comments, so a tag never sits inside one).
			while ( $b < $count && $blocks[ $b ]['start'] < $at ) {
				$t = $blocks[ $b++ ];

				if ( BlockGrammar::CLOSER === $t['kind'] ) {
					array_pop( $open );
				} elseif ( BlockGrammar::OPENER === $t['kind'] ) {
					$parent = [] !== $open ? end( $open ) : null;
					$open[] = [
						'attrs'  => is_array( $t['attrs'] ) ? $t['attrs'] : [],
						'frozen' => ( null !== $parent && $parent['frozen'] ) || ! empty( $t['attrs'][ BlockSkipFilter::SKIP_ATTRIBUTE ] ),
					];
				}
			}

			$raw     = substr( $content, $at, $token->value_length );
			$nearest = [] !== $open ? end( $open ) : null;

			if ( null !== $nearest && ( $nearest['frozen'] || self::json_holds( $nearest['attrs'], MarkupRemoval::url_target( $raw ), 0 ) ) ) {
				continue;
			}

			$tags[ $n ] = [ 'raw' => $raw ];
		}

		return [
			'tags' => $tags,
			'nav'  => $nav,
		];
	}

	/**
	 * Whether a block's attributes hold this URL as a string leaf (read as a browser reads it).
	 *
	 * @param array<mixed> $attrs Attributes.
	 * @param string       $url   URL as read.
	 * @param int          $depth Depth.
	 * @return bool
	 */
	private static function json_holds( array $attrs, string $url, int $depth ): bool {
		if ( $depth > self::JSON_DEPTH ) {
			return true;
		}

		foreach ( $attrs as $value ) {
			if ( is_string( $value ) && MarkupRemoval::url_target( $value ) === $url ) {
				return true;
			}

			if ( is_array( $value ) && self::json_holds( $value, $url, $depth + 1 ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A navigation item's `url` and `id` with their byte spans, else null (no url, a term, an id that is no int).
	 *
	 * @param string          $content Content.
	 * @param array{int, int} $json Attribute JSON byte range.
	 * @param array<mixed>    $attrs   Decoded attributes.
	 * @return array{url: string, id: int, url_span: array{int, int}, id_span: array{int, int}|null}|null
	 */
	private static function nav_item( string $content, array $json, array $attrs ): ?array {
		$kind = $attrs['kind'] ?? 'post-type';

		if ( ! is_string( $attrs['url'] ?? null ) || 'post-type' !== $kind || ( isset( $attrs['id'] ) && ! is_int( $attrs['id'] ) ) ) {
			return null;
		}

		$spans = self::top_level_spans( substr( $content, $json[0], $json[1] - $json[0] ) );

		if ( null === $spans || ! isset( $spans['url'] ) || ( isset( $attrs['id'] ) && ! isset( $spans['id'] ) ) ) {
			return null;
		}

		return [
			'url'      => $attrs['url'],
			'id'       => is_int( $attrs['id'] ?? null ) ? $attrs['id'] : 0,
			'url_span' => [ $json[0] + $spans['url'][0], $json[0] + $spans['url'][1] ],
			'id_span'  => isset( $spans['id'] ) ? [ $json[0] + $spans['id'][0], $json[0] + $spans['id'][1] ] : null,
		];
	}

	/**
	 * Key => [ start, end ] of each top-level value of a JSON object (the last of a repeated key, as json_decode()).
	 *
	 * @param string $json JSON object text.
	 * @return array<string, array{int, int}>|null
	 */
	public static function top_level_spans( string $json ): ?array {
		$len   = strlen( $json );
		$i     = 0;
		$out   = [];
		$depth = 0;
		$key   = null;
		$start = 0;
		$want  = 'key';

		while ( $i < $len ) {
			$c = $json[ $i ];

			if ( '"' === $c ) {
				$end = $i + 1;

				while ( $end < $len && '"' !== $json[ $end ] ) {
					$end += '\\' === $json[ $end ] ? 2 : 1;
				}

				if ( $end >= $len ) {
					return null;
				}

				if ( 1 === $depth && 'key' === $want ) {
					$key  = json_decode( substr( $json, $i, $end - $i + 1 ) );
					$want = 'colon';
				} elseif ( 1 === $depth && 'value' === $want ) {
					$out[ is_scalar( $key ) ? (string) $key : '' ] = [ $i, $end + 1 ];
					$want = 'comma';
				}

				$i = $end + 1;
				continue;
			}

			if ( '{' === $c || '[' === $c ) {
				if ( 1 === $depth && 'value' === $want ) {
					$want = 'nested';
				}

				++$depth;
			} elseif ( '}' === $c || ']' === $c ) {
				--$depth;

				if ( 1 === $depth && 'nested' === $want ) {
					$want = 'comma';
				}
			} elseif ( 1 === $depth && ':' === $c && 'colon' === $want ) {
				$want = 'value';
			} elseif ( 1 === $depth && ',' === $c ) {
				$want = 'key';
			} elseif ( 1 === $depth && 'value' === $want && 1 === preg_match( '/\G[-0-9a-z.+]+/i', $json, $m, 0, $i ) ) {
				$out[ is_scalar( $key ) ? (string) $key : '' ] = [ $i, $i + strlen( $m[0] ) ];
				$want = 'comma';
				$i   += strlen( $m[0] );
				continue;
			}

			++$i;
		}

		return 0 === $depth ? $out : null;
	}

	/**
	 * A string as serialize_block_attributes() writes it.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function json_string( string $value ): string {
		$json = (string) wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		return str_replace( [ '--', '<', '>', '&', '\\"' ], [ '\\u002d\\u002d', '\\u003c', '\\u003e', '\\u0026', '\\u0022' ], $json );
	}
}
