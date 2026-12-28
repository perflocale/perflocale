<?php
/**
 * The Visual view and the field rows of the Review update screen.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin\Review;

use PerfLocale\Admin\ReviewBlocks;
use PerfLocale\Resync\BlockCompare;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Prints the block rows side by side (readable text, word changes marked) and the title, excerpt and field rows. Every
 * text is escaped where it is printed; the only markup passed through is WordDiff's checked fragment.
 *
 * @phpstan-import-type Item from BlockRows
 */
final class ContentView {

	/** Opening tags with the language attributes of StringReview::lang_attrs() (checked through wp_kses). */
	private const LANG_TAGS = [
		'div'  => [
			'class' => true,
			'lang'  => true,
			'dir'   => true,
		],
		'span' => [
			'class' => true,
			'lang'  => true,
			'dir'   => true,
		],
	];

	/**
	 * Number of the next row heading id.
	 *
	 * @var int
	 */
	private int $next = 0;

	/**
	 * Whether a row already carries the summary's "left in the source language" anchor ({@see self::LEFT_ANCHOR}).
	 *
	 * @var bool
	 */
	public bool $left_marked = false;

	/** Id of the first part left in the source language; the Decision box summary links to it. */
	public const LEFT_ANCHOR = 'perflocale-review-left';

	/**
	 * Constructor.
	 *
	 * @param WordDiff $diff        The word diff, on the screen's budget.
	 * @param string   $left_t      Title of the earlier side ("Now in the translation").
	 * @param string   $right_t     Title of the later side ("After this update").
	 * @param string   $target      lang/dir attributes of the translation's text (' lang="de"').
	 * @param string   $source      lang/dir attributes of the source's text.
	 * @param string   $source_name The source language's name for "Left in English" ('' = the viewer may not read the source).
	 */
	public function __construct(
		private WordDiff $diff,
		private string $left_t,
		private string $right_t,
		private string $target = '',
		private string $source = '',
		private string $source_name = ''
	) {}

	/**
	 * The block rows.
	 *
	 * @param array<int, array<string, mixed>> $items BlockRows::$items.
	 * @phpstan-param list<Item> $items
	 * @return void
	 */
	public function blocks( array $items ): void {
		echo '<div class="perflocale-review-rows">';
		echo '<div class="perflocale-review-rows__heads" aria-hidden="true"><span>' . esc_html( $this->left_t ) . '</span><span>' . esc_html( $this->right_t ) . '</span></div>';

		foreach ( $items as $item ) {
			if ( 'run' === $item['type'] ) {
				$this->run( $item );
			} else {
				$this->block( $item );
			}
		}

		echo '</div>';
	}

	/**
	 * Classic content (no blocks): its parts rendered side by side, changed ones marked, unchanged runs folded.
	 *
	 * @param string $before Earlier content.
	 * @param string $now    Later content.
	 * @return void
	 */
	public function classic( string $before, string $now ): void {
		$pairs = ClassicDiff::pairs( $before, $now, $this->diff->budget() );

		if ( null !== $pairs && [] === array_filter( $pairs, static fn( array $p ): bool => BlockCompare::SAME !== $p['status'] ) ) {
			echo '<p class="description">' . esc_html__( 'No visible difference.', 'perflocale' ) . '</p>';

			return;
		}

		echo '<div class="perflocale-review-rows is-classic">';
		echo '<div class="perflocale-review-rows__heads" aria-hidden="true"><span>' . esc_html( $this->left_t ) . '</span><span>' . esc_html( $this->right_t ) . '</span></div>';

		if ( null === $pairs ) {
			echo '<p class="description">' . esc_html__( 'This content is too large to compare part by part here, so both versions are shown in full.', 'perflocale' ) . '</p>';
			$this->classic_whole( $before, $now );
			echo '</div>';

			return;
		}

		$same = [];

		foreach ( $pairs as $pair ) {
			if ( BlockCompare::SAME === $pair['status'] ) {
				$same[] = (string) $pair['now'];
				continue;
			}

			$this->classic_same( $same );
			$same = [];
			$this->classic_row( $pair['status'], ClassicDiff::label( (string) ( $pair['now'] ?? $pair['before'] ) ), $pair['before'], $pair['now'] );
		}

		$this->classic_same( $same );
		echo '</div>';
	}

	/**
	 * One classic row, marked as a block row: text segments with core's word diff, whole added or removed lines.
	 *
	 * @param string      $status BlockCompare status.
	 * @param string      $label  Row name.
	 * @param string|null $before Earlier part.
	 * @param string|null $now    Later part.
	 * @return void
	 */
	private function classic_row( string $status, string $label, ?string $before, ?string $now ): void {
		$this->classic_head( $status, $label );

		$left  = null === $before ? [] : BlockTexts::segments( $before );
		$right = null === $now ? [] : BlockTexts::segments( $now );
		$note  = '';

		if ( [] === $left && [] === $right ) {
			// A part with no text (a rule, an image with no file name): its rendered HTML in the line colour.
			$this->classic_rendered( $before, 'removed' );
			$this->classic_rendered( $now, 'added' );
			echo '</div>';
		} else {
			if ( null === $before || null === $now ) {
				$pair = [ WordDiff::lines( $left, 'removed' ), WordDiff::lines( $right, 'added' ) ];
			} else {
				$pair = $this->diff->segments( $left, $right );

				if ( null === $pair ) {
					$pair = [ WordDiff::plain( $left ), WordDiff::plain( $right ) ];
					$note = __( 'This part is too large to compare word by word here, so both versions are shown in full.', 'perflocale' );
				} elseif ( $left === $right ) {
					$note = __( 'Only the code changed here, for example a link or formatting. The Code view shows it.', 'perflocale' );
				}
			}

			$none = __( 'This part has no text.', 'perflocale' );
			$this->segment_cell( $this->left_t, $pair[0], null === $before, $none );
			$this->segment_cell( $this->right_t, $pair[1], null === $now, $none );
			echo '</div>';
		}

		if ( '' !== $note ) {
			echo '<p class="description perflocale-review-row__note">' . esc_html( $note ) . '</p>';
		}

		self::new_addresses( $before, $now );
		echo '</article>';
	}

	/**
	 * The link and media addresses a changed or added part brings: the text above does not show them.
	 *
	 * @param string|null $before Earlier part.
	 * @param string|null $now    Later part.
	 * @return void
	 */
	private static function new_addresses( ?string $before, ?string $now ): void {
		$new = null === $now ? [] : array_values( array_diff( BlockTexts::addresses( $now ), BlockTexts::addresses( $before ?? '' ) ) );

		if ( [] === $new ) {
			return;
		}

		echo '<p class="description perflocale-review-row__note">' . esc_html( _n( 'New link or media address in this part:', 'New link or media addresses in this part:', count( $new ), 'perflocale' ) );

		foreach ( array_slice( $new, 0, 10 ) as $url ) {
			echo ' <code>' . esc_html( strlen( $url ) > 300 ? wp_html_excerpt( $url, 300, '...' ) : $url ) . '</code>';
		}

		echo count( $new ) > 10 ? ' ' . esc_html__( 'The Code view shows the others.', 'perflocale' ) . '</p>' : '</p>';
	}

	/**
	 * Classic content over the diff budget: both versions rendered whole, unmarked (the screen says why).
	 *
	 * @param string $before Earlier content.
	 * @param string $now    Later content.
	 * @return void
	 */
	private function classic_whole( string $before, string $now ): void {
		$this->classic_head( BlockCompare::CHANGED, __( 'Classic content', 'perflocale' ) );

		foreach ( [ $this->left_t => $before, $this->right_t => $now ] as $title => $part ) {
			$this->cell( (string) $title, '<div class="perflocale-review-rendered">' . ClassicDiff::shown( $part ) . '</div>', '' );
		}

		echo '</div>';
		self::new_addresses( $before, $now );
		echo '</article>';
	}

	/**
	 * A classic row's opening: the article, its name and state pill, and the cells' wrapper.
	 *
	 * @param string $status BlockCompare status.
	 * @param string $label  Row name.
	 * @return void
	 */
	private function classic_head( string $status, string $label ): void {
		$id    = 'perflocale-review-row-' . $this->next++;
		$badge = [
			BlockCompare::CHANGED => __( 'Changed', 'perflocale' ),
			BlockCompare::ADDED   => __( 'Added', 'perflocale' ),
			BlockCompare::REMOVED => __( 'Removed', 'perflocale' ),
		][ $status ] ?? '';

		echo '<article class="perflocale-review-row is-' . esc_attr( $status ) . '" aria-labelledby="' . esc_attr( $id ) . '">';
		echo '<div class="perflocale-review-row__head"><h3 class="perflocale-review-row__name" id="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</h3>';
		echo '' === $badge ? '' : ' <span class="perflocale-review-badge is-' . esc_attr( $status ) . '">' . esc_html( $badge ) . '</span>';
		echo '</div><div class="perflocale-review-row__cells">';
	}

	/**
	 * One cell of a classic part with no text: its HTML through kses, as a whole removed or added line.
	 *
	 * @param string|null $part A part; null = not on this side.
	 * @param string      $line 'removed' or 'added'.
	 * @return void
	 */
	private function classic_rendered( ?string $part, string $line ): void {
		$title = 'removed' === $line ? $this->left_t : $this->right_t;

		if ( null === $part ) {
			$this->cell( $title, '', __( 'Not in this version', 'perflocale' ) );

			return;
		}

		$this->cell( $title, '<div class="perflocale-review-rendered perflocale-review-line is-' . $line . '">' . WordDiff::said( $line ) . ClassicDiff::shown( $part ) . '</div>', '' );
	}

	/**
	 * A folded run of unchanged classic parts, rendered once (both sides are the same).
	 *
	 * @param list<string> $parts Parts.
	 * @return void
	 */
	private function classic_same( array $parts ): void {
		$n = count( $parts );

		if ( 0 === $n ) {
			return;
		}

		/* translators: %d: number of unchanged paragraphs, headings or lists. */
		echo '<details class="perflocale-review-same"><summary>' . esc_html( sprintf( _n( 'Show %d unchanged part', 'Show %d unchanged parts', $n, 'perflocale' ), $n ) ) . '</summary>';
		echo wp_kses( '<div class="perflocale-review-rendered"' . $this->target . '>', self::LANG_TAGS ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Checked through wp_kses.

		foreach ( $parts as $part ) {
			echo ClassicDiff::shown( $part ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Through kses in shown().
		}

		echo '</div></details>';
	}

	/**
	 * One field row; nothing for a field with no text on either side.
	 *
	 * @param string $label   The field's name (plain text).
	 * @param string $before  Earlier value.
	 * @param string $after   Later value.
	 * @param bool   $removed Whether the update removes the field.
	 * @param string $key     The field's key, shown beside a name that is not the key itself; '' for none.
	 * @return void
	 */
	public function field( string $label, string $before, string $after, bool $removed = false, string $key = '' ): void {
		if ( '' === $before && '' === $after && ! $removed ) {
			return;
		}

		$id = 'perflocale-review-field-' . $this->next++;
		echo '<div class="perflocale-review-field" role="group" aria-labelledby="' . esc_attr( $id ) . '">';
		echo '<h3 class="perflocale-review-field__name" id="' . esc_attr( $id ) . '">' . esc_html( $label ) . ( '' !== $key ? ' <code class="perflocale-review-field__key">' . esc_html( $key ) . '</code>' : '' ) . '</h3>';

		if ( $before === $after && ! $removed ) {
			$this->cell( $this->left_t, '<span class="perflocale-review-text">' . esc_html( $before ) . '</span>', '' );
			$this->cell( $this->right_t, '', __( 'No change', 'perflocale' ) );
			echo '</div>';

			return;
		}

		$pair = $removed ? [ WordDiff::mark( 'del', esc_html( $before ) ), '' ] : $this->diff->text( $before, $after );

		if ( null === $pair ) {
			$pair = [ esc_html( $before ), esc_html( $after ) ];
			$note = __( 'This change is too large to compare word by word here, so both versions are shown in full.', 'perflocale' );
		}

		$this->cell( $this->left_t, '' === $before ? '' : '<span class="perflocale-review-text">' . $pair[0] . '</span>', '' === $before ? __( 'Empty', 'perflocale' ) : '' );
		$this->cell( $this->right_t, $removed || '' === $after ? '' : '<span class="perflocale-review-text">' . $pair[1] . '</span>', $removed ? __( 'Removed', 'perflocale' ) : ( '' === $after ? __( 'Empty', 'perflocale' ) : '' ) );

		if ( isset( $note ) ) {
			echo '<p class="description perflocale-review-field__note">' . esc_html( $note ) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * A folded run of unchanged blocks.
	 *
	 * @param array<string, mixed> $item The run.
	 * @phpstan-param Item $item
	 * @return void
	 */
	private function run( array $item ): void {
		$n = count( $item['items'] );
		/* translators: %d: number of blocks */
		$summary = sprintf( _n( 'Show %d unchanged block', 'Show %d unchanged blocks', $n, 'perflocale' ), $n );

		echo '<details class="perflocale-review-same" data-perflocale-review-same="' . esc_attr( (string) $n ) . '"><summary>' . esc_html( $summary ) . '</summary>';

		foreach ( $item['items'] as $block ) {
			echo '<div class="perflocale-review-same__block">';
			echo '<p class="perflocale-review-same__name">' . esc_html( self::heading( $block['label'], $item['inside'] ) ) . '</p>';
			$this->segments( WordDiff::plain( BlockTexts::segments( $block['now'] ) ), $this->target, __( 'This block has no text.', 'perflocale' ) );
			echo '</div>';
		}

		echo '</details>';
	}

	/**
	 * One changed, added, removed or person row.
	 *
	 * @param array<string, mixed> $item The row.
	 * @phpstan-param Item $item
	 * @return void
	 */
	private function block( array $item ): void {
		$status = $item['status'];
		$id     = 'perflocale-review-row-' . $this->next++;
		$before = null === $item['before'] ? [] : BlockTexts::segments( $item['before'] );
		$now    = null === $item['now'] ? [] : BlockTexts::segments( $item['now'] );

		$badges = $this->badges( $item );
		// The first row left in the source language is the summary link's target; tabindex lets the link move focus.
		$anchor = isset( $badges['source'] ) && ! $this->left_marked;

		if ( $anchor ) {
			$this->left_marked = true;
		}

		echo '<article class="perflocale-review-row is-' . esc_attr( str_replace( '_', '-', $status ) ) . '"' . ( $anchor ? ' id="' . esc_attr( self::LEFT_ANCHOR ) . '" tabindex="-1"' : '' ) . ' aria-labelledby="' . esc_attr( $id ) . '">';
		echo '<div class="perflocale-review-row__head"><h3 class="perflocale-review-row__name" id="' . esc_attr( $id ) . '">' . esc_html( self::heading( $item['label'], $item['inside'] ) ) . '</h3>';

		foreach ( $badges as $class => $text ) {
			echo ' <span class="perflocale-review-badge is-' . esc_attr( $class ) . '">' . esc_html( $text ) . '</span>';
		}

		echo '</div>';
		$this->sources( $item['parts'] );

		$note = '';

		if ( null === $item['before'] || null === $item['now'] ) {
			$pair = [ WordDiff::lines( $before, 'removed' ), WordDiff::lines( $now, 'added' ) ];
		} else {
			$pair = $this->diff->segments( $before, $now );

			if ( null === $pair ) {
				$pair = [ WordDiff::plain( $before ), WordDiff::plain( $now ) ];
				$note = __( 'This block is too large to compare word by word here, so both versions are shown in full.', 'perflocale' );
			} elseif ( $before === $now && $item['before'] !== $item['now'] ) {
				$note = __( 'Only the code changed here, for example a link or formatting. The Code view shows it.', 'perflocale' );
			}
		}

		echo '<div class="perflocale-review-row__cells">';
		$this->segment_cell( $this->left_t, $pair[0], null === $item['before'] );
		$this->segment_cell( $this->right_t, $pair[1], null === $item['now'] );
		echo '</div>';

		if ( BlockRows::PERSON_KEPT === $status ) {
			$note = __( 'A person wrote this. The update leaves it as it is. To use the new source text here, change it in the editor.', 'perflocale' );
		} elseif ( '' === $note && null !== ReviewBlocks::text_preview( $item['now'] ?? $item['before'] ) ) {
			$note = __( 'Shown as text: a block from another plugin cannot be previewed here. The editor shows it.', 'perflocale' );
		}

		if ( '' !== $note ) {
			echo '<p class="description perflocale-review-row__note">' . esc_html( $note ) . '</p>';
		}

		self::new_addresses( $item['before'], $item['now'] );
		echo '</article>';
	}

	/**
	 * The badges of a row: its state, then what its parts say.
	 *
	 * @param array<string, mixed> $item The row.
	 * @phpstan-param Item $item
	 * @return array<string, string> Class => text.
	 */
	private function badges( array $item ): array {
		$out    = [
			BlockCompare::CHANGED      => [ 'changed', __( 'Changed', 'perflocale' ) ],
			BlockCompare::ADDED        => [ 'added', __( 'Added', 'perflocale' ) ],
			BlockCompare::REMOVED      => [ 'removed', __( 'Removed', 'perflocale' ) ],
			BlockRows::PERSON_KEPT     => [ 'person', __( 'Written by a person: kept', 'perflocale' ) ],
			BlockRows::PERSON_REPLACED => [ 'person-replaced', __( 'Written by a person: replaced', 'perflocale' ) ],
		][ $item['status'] ] ?? null;
		$badges = null === $out ? [] : [ $out[0] => $out[1] ];

		foreach ( $item['parts'] as $part ) {
			$status  = Scalar::str( $part['status'] ?? '' );
			$machine = true === ( $part['machine'] ?? null );

			if ( $machine ) {
				$badges['machine'] = __( 'Machine translated', 'perflocale' );
			} elseif ( 'fuzzy' === $status ) {
				$badges['fuzzy'] = __( 'Near match', 'perflocale' );
			} elseif ( '' !== $this->source_name && 'removed' !== $status && '' !== Scalar::str( $part['source'] ?? '' ) && Scalar::str( $part['source'] ?? '' ) === Scalar::str( $part['proposed'] ?? '' ) ) {
				/* translators: %s: the source language's name, such as "English". */
				$badges['source'] = sprintf( __( 'Left in %s', 'perflocale' ), $this->source_name );
			}
		}

		return $badges;
	}

	/**
	 * The new source text behind a row, only for a viewer who may read the source.
	 *
	 * @param list<array<mixed>> $parts The row's parts.
	 * @return void
	 */
	private function sources( array $parts ): void {
		if ( '' === $this->source_name ) {
			return;
		}

		$tags = [ 'span' => self::LANG_TAGS['span'] ];

		foreach ( $parts as $part ) {
			$text = BlockTexts::plain( Scalar::str( $part['source'] ?? '' ) );

			if ( '' === $text || 'removed' === ( $part['status'] ?? '' ) ) {
				continue;
			}

			/* translators: %s: the new source text of a block. */
			echo '<p class="perflocale-review-row__source">' . sprintf( esc_html__( 'Source: %s', 'perflocale' ), wp_kses( '<span' . $this->source . '>', $tags ) . esc_html( $text ) . '</span>' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped label; the span through wp_kses, the text through esc_html.
		}
	}

	/**
	 * One cell of segments; an absent side says so.
	 *
	 * @param string                                                $title   The column's title (a label on phones, for screen readers everywhere).
	 * @param list<array{kind: string, html: string, line: string}> $shown   Escaped segments.
	 * @param bool                                                  $missing Whether this side has no block.
	 * @param string                                                $none    Text when the side has no text ('' = the block's).
	 * @return void
	 */
	private function segment_cell( string $title, array $shown, bool $missing, string $none = '' ): void {
		if ( $missing ) {
			$this->cell( $title, '', __( 'Not in this version', 'perflocale' ) );

			return;
		}

		ob_start();
		$this->segments( $shown, '', '' === $none ? __( 'This block has no text.', 'perflocale' ) : $none );
		$this->cell( $title, (string) ob_get_clean(), '' );
	}

	/**
	 * A cell: its title, then the translation's text (with its language) or admin text.
	 *
	 * @param string $title The column title.
	 * @param string $html  Escaped text HTML; '' when the cell holds only admin text.
	 * @param string $admin Admin text (plain).
	 * @return void
	 */
	private function cell( string $title, string $html, string $admin ): void {
		echo '<div class="perflocale-review-cell"><span class="perflocale-review-cell__title">' . esc_html( $title ) . '</span>';

		if ( '' !== $html ) {
			// The text was escaped when it was built; the language goes on its own element, not on the admin text.
			echo wp_kses( '<div class="perflocale-review-cell__text"' . $this->target . '>', self::LANG_TAGS ) . $html . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped segments and WordDiff's checked fragment.
		}

		if ( '' !== $admin ) {
			echo '<p class="perflocale-review-cell__empty">' . esc_html( $admin ) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * Segments as paragraphs and lists (headings as styled paragraphs: the screen's own heading outline stays); an added
	 * or removed one carries its line colour class.
	 *
	 * @param list<array{kind: string, html: string, line: string}> $shown Escaped segments.
	 * @param string                                                $lang  lang/dir attributes for the wrapper ('' = none).
	 * @param string                                                $none  Text when there is none.
	 * @return void
	 */
	private function segments( array $shown, string $lang, string $none ): void {
		if ( [] === $shown ) {
			echo '<p class="perflocale-review-cell__empty">' . esc_html( $none ) . '</p>';

			return;
		}

		if ( '' !== $lang ) {
			echo wp_kses( '<div class="perflocale-review-cell__text"' . $lang . '>', self::LANG_TAGS );
		}

		$list = '';

		foreach ( $shown as $seg ) {
			$tag = 'li' === $seg['kind'] ? 'ul' : ( 'oli' === $seg['kind'] ? 'ol' : '' );

			if ( $tag !== $list ) {
				echo '' === $list ? '' : '</' . $list . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 'ul' or 'ol'.
				echo '' === $tag ? '' : '<' . $tag . ' class="perflocale-review-text__list">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 'ul' or 'ol'.
				$list = $tag;
			}

			$line = '' !== $seg['line'] ? 'perflocale-review-line is-' . $seg['line'] : '';

			if ( '' !== $tag ) {
				echo '<li' . ( '' !== $line ? ' class="' . esc_attr( $line ) . '"' : '' ) . '>' . $seg['html'] . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped segment.
				continue;
			}

			echo '<p class="' . esc_attr( trim( 'perflocale-review-text is-' . $seg['kind'] . ' ' . $line ) ) . '">' . $seg['html'] . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped segment.
		}

		echo '' === $list ? '' : '</' . $list . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 'ul' or 'ol'.

		if ( '' !== $lang ) {
			echo '</div>';
		}
	}

	/**
	 * A row heading: the block's label, with its container.
	 *
	 * @param string $label  Block label.
	 * @param string $inside Container label ('' at the top).
	 * @return string
	 */
	private static function heading( string $label, string $inside ): string {
		/* translators: 1: block name ("Paragraph"), 2: the block it sits in ("Group"). */
		return '' === $inside ? $label : sprintf( __( '%1$s (inside %2$s)', 'perflocale' ), $label, $inside );
	}
}
