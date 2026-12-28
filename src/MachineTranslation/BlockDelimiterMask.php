<?php
/**
 * Holds block delimiters back from a machine-translation provider.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\MachineTranslation;

use PerfLocale\Translation\BlockAttributeSource;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Swaps every block delimiter for an opaque placeholder before the provider call and restores it byte for byte.
 *
 * An HTML comment, or an empty `<pfl-b>` element for a provider that returns comments as text: see
 * docs-ai/11-code-rationale.md, "BlockDelimiterMask: placeholder form and attribute segments".
 */
final class BlockDelimiterMask {

	/**
	 * Nonce in every placeholder: a hash of the content, so the same content gives the same pieces (PieceAnswers); a
	 * content cannot hold the hash of itself.
	 *
	 * @var string
	 */
	private string $nonce;

	/**
	 * The delimiters as BlockStructureGuard::delimiters() read them from the content.
	 *
	 * @var array<int, array{kind: string, name: string, attrs: bool, start: int, end: int, decoded: array<mixed>|null, json: array{int, int}|null}>
	 */
	private array $tokens = [];

	/**
	 * Whether placeholders are `<pfl-b>` elements instead of comments.
	 *
	 * @var bool
	 */
	private bool $elements = false;

	/**
	 * The content with its delimiters replaced.
	 *
	 * @var string
	 */
	private string $masked = '';

	/**
	 * Original delimiter text by index.
	 *
	 * @var array<int, string>
	 */
	private array $delimiters = [];

	/**
	 * Delimiter text that is no delimiter, held back too: index => true.
	 *
	 * @var array<int, true>
	 */
	private array $spans = [];

	/**
	 * Delimiters that carry comment text: index => [ block name, void, decoded attributes ].
	 *
	 * @var array<int, array{0: string, 1: bool, 2: array<mixed>}>
	 */
	private array $openers = [];

	/**
	 * Segments sent besides the content: [ delimiter index, attribute name, value ].
	 *
	 * @var array<int, array{0: int, 1: string, 2: string}>
	 */
	private array $segments = [];

	/**
	 * Delimiter texts restore() wrote: the originals and the rebuilt starts.
	 *
	 * @var array<string, true>
	 */
	private array $trusted = [];

	/**
	 * Constructor.
	 *
	 * @param string $content Content whose hash is the nonce.
	 */
	private function __construct( string $content ) {
		$this->nonce = substr( hash( 'sha256', $content ), 0, 12 );
	}

	/**
	 * Mask the block delimiters of a content.
	 *
	 * @param string        $content  Content as it is sent.
	 * @param bool          $elements Placeholders as empty `<pfl-b>` elements ({@see AbstractProvider::placeholders_as_elements()}).
	 * @param callable|null $holds    Whether an opener's bytes hold a shortcode the content mask would hold back.
	 * @return self|null Null when the content has no readable block delimiter: it is sent as it is.
	 * @phpstan-param (callable(string): bool)|null $holds
	 */
	public static function mask( string $content, bool $elements = false, ?callable $holds = null ): ?self {
		if ( ! \PerfLocale\Util\BlockGrammar::may_hold( $content ) ) {
			return null;
		}

		$tokens = BlockStructureGuard::delimiters( $content );

		if ( null === $tokens || [] === $tokens ) {
			return null;
		}

		$mask           = new self( $content );
		$mask->elements = $elements;
		$mask->tokens   = $tokens;
		$offset         = 0;
		$cuts           = [];
		$from           = 0;
		$next           = count( $tokens );

		// Delimiter text between the delimiters goes as a placeholder too (a provider may decode it into a delimiter);
		// cuts are added in text order.
		foreach ( [ ...$tokens, [ 'start' => strlen( $content ), 'end' => 0 ] ] as $i => $t ) {
			foreach ( self::stray_spans( $content, $from, $t['start'] ) as [ $start, $end ] ) {
				$cuts[ $start ]        = [ $end, $next ];
				$mask->spans[ $next++ ] = true;
			}

			if ( isset( $tokens[ $i ] ) ) {
				$cuts[ $t['start'] ] = [ $t['end'], $i ];
				$from                = $t['end'];
			}
		}

		foreach ( $cuts as $start => [ $end, $i ] ) {
			$text = substr( $content, $start, $end - $start );

			$mask->masked          .= substr( $content, $offset, $start - $offset ) . $mask->placeholder( $i );
			$mask->delimiters[ $i ] = $text;
			$offset                 = $end;

			if ( isset( $mask->spans[ $i ] ) ) {
				continue;
			}

			$t                      = $tokens[ $i ];
			$mask->trusted[ $text ] = true;

			// An opener holding a shortcode (or its placeholder) stays whole: re-serializing would change it.
			if ( 'end' === $t['kind'] || ! $t['attrs'] || null === $t['json'] || str_contains( $text, '<!-- pfl-s-' ) || ( null !== $holds && $holds( $text ) ) ) {
				continue;
			}

			// Segments only when the raw JSON decodes to core's attributes (no substitution): else the opener stays whole.
			$attrs = json_decode( substr( $content, $t['json'][0], $t['json'][1] - $t['json'][0] ), true );

			if ( ! is_array( $attrs ) || $attrs !== $t['decoded'] ) {
				continue;
			}

			$names = BlockAttributeSource::comment_text_names( $t['name'], $attrs );

			if ( [] === $names ) {
				continue;
			}

			$mask->openers[ $i ] = [ $t['name'], 'void' === $t['kind'], $attrs ];

			foreach ( $names as $name ) {
				$mask->segments[] = [ $i, $name, is_string( $attrs[ $name ] ) ? $attrs[ $name ] : '' ];
			}
		}

		$mask->masked .= substr( $content, $offset );

		return $mask;
	}

	/**
	 * The content to send.
	 *
	 * @return string
	 */
	public function text(): string {
		return $this->masked;
	}

	/**
	 * The comment-attribute texts to send, in order, after the content.
	 *
	 * @return array<int, string>
	 */
	public function segment_texts(): array {
		return array_map( static fn( array $s ): string => $s[2], $this->segments );
	}

	/**
	 * Put the delimiters back into a translated content.
	 *
	 * @param string             $translated Provider answer for the content.
	 * @param array<int, string> $segments   Provider answers for segment_texts(), in order.
	 * @return string The content with its delimiters.
	 *
	 * @throws NotSavedException When a placeholder is missing, repeated or unknown.
	 */
	public function restore( string $translated, array $segments ): string {
		$translated = PlaceholderCheck::respaced( $translated );
		$sent       = [];

		foreach ( array_keys( $this->delimiters ) as $i ) {
			$sent[] = $this->placeholder( $i );
		}

		$damaged = PlaceholderCheck::damaged( $translated, $sent, $this->any_pattern() );

		// Each once and in the order sent: a provider never moves block structure.
		if ( 0 === $damaged && ( false === preg_match_all( $this->any_pattern(), $translated, $found ) || $found[0] !== $sent ) ) {
			throw new NotSavedException( esc_html( BlockStructureGuard::reason( __( 'the block markers sent to the provider came back in another order', 'perflocale' ) ) ) );
		}

		if ( $damaged > 0 ) {
			throw new NotSavedException(
				esc_html(
					BlockStructureGuard::reason(
						sprintf(
							/* translators: 1: number of block markers that came back damaged, 2: number sent. */
							__( '%1$d of the %2$d block markers sent to the provider came back missing, changed or more than once', 'perflocale' ),
							$damaged,
							count( $sent )
						)
					)
				)
			);
		}

		$texts = $this->delimiters;

		// Each opener's segments, in the order they were sent.
		$by_opener = [];

		foreach ( $this->segments as $k => [ $index ] ) {
			$by_opener[ $index ][] = $k;
		}

		foreach ( $this->openers as $i => [ $name, $void, $attrs ] ) {
			foreach ( $by_opener[ $i ] ?? [] as $k ) {
				[ , $attr, $value ] = $this->segments[ $k ];

				$out            = TranslationService::sanitize_mt_html( (string) ( $segments[ $k ] ?? '' ) );
				$attrs[ $attr ] = '' === trim( $out ) ? $value : $out;
			}

			$texts[ $i ]                   = '<!-- wp:' . strip_core_block_namespace( $name ) . ' ' . serialize_block_attributes( $attrs ) . ' ' . ( $void ? '/' : '' ) . '-->';
			$this->trusted[ $texts[ $i ] ] = true;
		}

		$map = [];

		foreach ( $texts as $i => $text ) {
			$map[ $this->placeholder( $i ) ] = $text;
		}

		return strtr( $translated, $map );
	}

	/**
	 * Any token of this mask's placeholders: either form, any pfl-b tag or bare nonce token, so a marker moved between
	 * forms is damage.
	 *
	 * @return string
	 */
	public function any_pattern(): string {
		return '/<!--\s*pfl-b-' . $this->nonce . '-\d+\s*-->|<pfl-b\b[^>]*+>(?:\s*+<\/pfl-b>)?|<\/pfl-b>|(?:pfl-b-)?' . $this->nonce . '-\d+/';
	}

	/**
	 * Each delimiter's kind, name and placeholder span in text(), in order.
	 *
	 * @return list<array{kind: string, name: string, start: int, end: int}>
	 */
	public function layout(): array {
		$out   = [];
		$shift = 0;

		foreach ( $this->delimiters as $i => $text ) {
			$length = strlen( $this->placeholder( $i ) );

			if ( ! isset( $this->spans[ $i ] ) ) {
				$t     = $this->tokens[ $i ];
				$start = $t['start'] + $shift;
				$out[] = [
					'kind'  => $t['kind'],
					'name'  => $t['name'],
					'start' => $start,
					'end'   => $start + $length,
				];
			}

			$shift += $length - strlen( $text );
		}

		return $out;
	}

	/**
	 * Delimiter texts this mask wrote back.
	 *
	 * @return array<string, true>
	 */
	public function trusted(): array {
		return $this->trusted;
	}

	/**
	 * Byte ranges of the delimiters of a content.
	 *
	 * @param string $html Content.
	 * @return list<array{int, int}>
	 */
	public static function ranges( string $html ): array {
		$out = [];

		foreach ( BlockStructureGuard::delimiters( $html ) ?? [] as $t ) {
			$out[] = [ $t['start'], $t['end'] ];
		}

		return $out;
	}

	/**
	 * Whether preparing a content added no delimiter: those of the prepared text are, in order and by bytes, a
	 * subsequence of the original's (a delimiter held back whole inside other markup may be missing).
	 *
	 * @param string $original Content before the placeholders.
	 * @param string $prepared Content after them.
	 * @return bool
	 */
	public static function kept_by( string $original, string $prepared ): bool {
		$was = BlockStructureGuard::delimiters( $original );
		$now = BlockStructureGuard::delimiters( $prepared );

		// A failed read never grants.
		if ( null === $was || null === $now ) {
			return false;
		}

		$i     = 0;
		$count = count( $was );

		foreach ( $now as $t ) {
			$text = substr( $prepared, $t['start'], $t['end'] - $t['start'] );

			while ( $i < $count && substr( $original, $was[ $i ]['start'], $was[ $i ]['end'] - $was[ $i ]['start'] ) !== $text ) {
				++$i;
			}

			if ( $i >= $count ) {
				return false;
			}

			++$i;
		}

		return true;
	}

	/**
	 * Every delimiter text of a content.
	 *
	 * @param string $html Content.
	 * @return array<string, true>
	 */
	public static function delimiter_texts( string $html ): array {
		$out = [];

		foreach ( BlockStructureGuard::delimiters( $html ) ?? [] as $t ) {
			$out[ substr( $html, $t['start'], $t['end'] - $t['start'] ) ] = true;
		}

		return $out;
	}

	/**
	 * Put trusted delimiter bytes back after sanitizing (wp_kses() turns a bare `&` in an attribute into `&amp;`).
	 *
	 * Only when kind and name of every delimiter match in order; any other delimiter keeps its sanitized text.
	 *
	 * @param string                                $sanitized Content after sanitize_mt_html().
	 * @param string                                $before    The same content before it.
	 * @param array<string, true>                   $masked    The mask's delimiter texts (BlockDelimiterMask::trusted()).
	 * @param string                                $stored    The source's stored content.
	 * @param \PerfLocale\Translation\SourceVerdict $verdict   Verdict on the source's writers: no set without with_actor().
	 * @return string
	 */
	public static function keep_delimiters( string $sanitized, string $before, array $masked, string $stored, \PerfLocale\Translation\SourceVerdict $verdict ): string {
		$trusted = $verdict->with_actor() ? $masked + self::delimiter_texts( $stored ) : [];
		$after   = BlockStructureGuard::delimiters( $sanitized );
		$source  = BlockStructureGuard::delimiters( $before );

		if ( null === $after || null === $source || count( $after ) !== count( $source ) ) {
			return $sanitized;
		}

		$out    = '';
		$offset = 0;

		foreach ( $after as $i => $t ) {
			if ( $t['kind'] !== $source[ $i ]['kind'] || $t['name'] !== $source[ $i ]['name'] ) {
				return $sanitized;
			}

			$was  = substr( $before, $source[ $i ]['start'], $source[ $i ]['end'] - $source[ $i ]['start'] );
			$out .= substr( $sanitized, $offset, $t['start'] - $offset )
				. ( isset( $trusted[ $was ] ) ? $was : substr( $sanitized, $t['start'], $t['end'] - $t['start'] ) );

			$offset = $t['end'];
		}

		return $out . substr( $sanitized, $offset );
	}

	/**
	 * Delimiter text that is no delimiter between two delimiters, as a browser, or a provider decoding once more, reads
	 * it (`<!-- wp:` or `<!-- /wp:`): a comment holding it whole, and in text up to its `-->` or the text's end.
	 * Never inside a tag: a placeholder there would break it.
	 *
	 * @param string $html Content.
	 * @param int    $from Start of the stretch.
	 * @param int    $to   Its end.
	 * @return list<array{0: int, 1: int}> Byte spans in $html.
	 */
	private static function stray_spans( string $html, int $from, int $to ): array {
		$gap = substr( $html, $from, $to - $from );

		if ( ! str_contains( $gap, '&' ) && ! str_contains( $gap, '<!--' ) ) {
			return [];
		}

		$out = [];
		$len = strlen( $gap );
		$at  = 0;

		while ( $at < $len ) {
			$lt = 1 === preg_match( '/<[!\/?A-Za-z]/', $gap, $m, PREG_OFFSET_CAPTURE, $at ) ? $m[0][1] : $len;

			foreach ( $lt > $at ? self::text_spans( substr( $gap, $at, $lt - $at ) ) : [] as [ $start, $end ] ) {
				$out[] = [ $from + $at + $start, $from + $at + $end ];
			}

			if ( $lt >= $len ) {
				break;
			}

			if ( 0 === substr_compare( $gap, '<!--', $lt, 4 ) ) {
				// Ends as a browser ends a comment: `-->` from `<!-` on (`<!-->` too), or an earlier `--!>`; searched
				// only up to that `-->`, so each comment is read once.
				$close = strpos( $gap, '-->', $lt + 2 );
				$end   = false === $close ? $len : $close + 3;
				$bang  = strpos( substr( $gap, $lt + 4, $end - $lt - 4 ), '--!>' );
				$at    = false === $bang ? $end : $lt + 4 + $bang + 4;

				if ( [] !== BlockStructureGuard::stray_starts( self::decoded( substr( $gap, $lt, $at - $lt ) )[0] ) ) {
					$out[] = [ $from + $lt, $from + $at ];
				}

				continue;
			}

			$at = 1 === preg_match( '/\G<[^>"\']*+(?:(?:"[^"]*+"|\'[^\']*+\')[^>"\']*+)*+>/', $gap, $m, 0, $lt ) ? $lt + strlen( $m[0] ) : $len;
		}

		return $out;
	}

	/**
	 * Spans of a text run that read as a delimiter's start once decoded (browser, then one more level).
	 *
	 * @param string $text Text without markup.
	 * @return list<array{0: int, 1: int}> Byte spans in $text.
	 */
	private static function text_spans( string $text ): array {
		if ( ! str_contains( $text, '&' ) ) {
			return [];
		}

		[ $two, $first, $second ] = self::decoded( $text );

		$out  = [];
		$next = 0;
		$raw  = static fn( int $pos, bool $end ): int => \PerfLocale\Resync\MarkupRemoval::raw_offset( $first, \PerfLocale\Resync\MarkupRemoval::raw_offset( $second, $pos, $end ), $end );

		foreach ( BlockStructureGuard::stray_starts( $two ) as $start ) {
			if ( $start < $next ) {
				continue;
			}

			$close = strpos( $two, '-->', $start + 4 );
			$next  = false === $close ? strlen( $two ) : $close + 3;
			$out[] = [ $raw( $start, false ), $raw( $next, true ) ];
		}

		return $out;
	}

	/**
	 * A text read as a provider decoding once more reads it: text references decoded twice, with both levels' references.
	 *
	 * @param string $text Text.
	 * @return array{0: string, 1: list<array{0: int, 1: int, 2: int, 3: int}>, 2: list<array{0: int, 1: int, 2: int, 3: int}>}
	 */
	private static function decoded( string $text ): array {
		[ $one, $first ]  = \PerfLocale\Resync\MarkupRemoval::decode_text( $text );
		[ $two, $second ] = \PerfLocale\Resync\MarkupRemoval::decode_text( $one );

		return [ $two, $first, $second ];
	}

	/**
	 * Placeholder for a delimiter.
	 *
	 * @param int $index Delimiter index.
	 * @return string
	 */
	private function placeholder( int $index ): string {
		return $this->elements
			? '<pfl-b data-i="' . $this->nonce . '-' . $index . '"></pfl-b>'
			: '<!-- pfl-b-' . $this->nonce . '-' . $index . ' -->';
	}
}
