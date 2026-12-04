<?php
/**
 * The block-by-block "Content" section of the Review update screen.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin;

use PerfLocale\Resync\BlockCompare;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Before and now of a post's content, block by block: a Visual tab (the block editor's read-only preview, built by
 * review-visual.js) and a Code tab (each block's markup, a changed one as a text diff). The editor's scripts and styles
 * load only when this section shows blocks; without JavaScript the Code tab shows alone.
 *
 * @phpstan-import-type Row from BlockCompare
 */
final class ReviewBlocks {

	/** Characters of plain text the Visual tab shows for a block from another plugin. */
	public const TEXT_CHARS = 200;

	/** Script handle of the Visual tab. */
	public const SCRIPT = 'perflocale-review-visual';

	/** Ids of the tabs and panels (one section per screen). */
	private const TAB_VISUAL   = 'perflocale-review-tab-visual';
	private const TAB_CODE     = 'perflocale-review-tab-code';
	private const PANEL_VISUAL = 'perflocale-review-panel-visual';
	private const PANEL_CODE   = 'perflocale-review-panel-code';

	/** The block editor context name of the preview's settings. */
	private const EDITOR_CONTEXT = 'perflocale/review-update';

	/** Settings of the block editor the preview needs (styles, theme.json features, layout). */
	private const EDITOR_SETTINGS = [ 'styles', '__unstableResolvedAssets', '__experimentalFeatures', '__unstableIsBlockBasedTheme', 'disableLayoutStyles', 'alignWide', 'colors', 'gradients', 'fontSizes', 'spacingSizes' ];

	/**
	 * Number of the next block anchor.
	 *
	 * @var int
	 */
	private int $anchor = 0;

	/**
	 * Draws a text diff: (left, right, left title, right title).
	 *
	 * @var callable(string, string, string, string): void
	 */
	private $texts;

	/**
	 * A proposal's parts the views label: proposed text, the original's plain text, whether machine translation wrote it.
	 *
	 * @var list<array{proposed: string, original: string, machine: bool}>
	 */
	private array $parts = [];

	/**
	 * The original's language name for "Original (English): ..."; '' shows no original.
	 *
	 * @var string
	 */
	private string $source_lang = '';

	/**
	 * Parts already labelled in the view being drawn (by index into $parts).
	 *
	 * @var array<int, true>
	 */
	private array $used = [];

	/**
	 * Constructor.
	 *
	 * @param callable $texts Draws a text diff within the screen's diff budget.
	 * @phpstan-param callable(string, string, string, string): void $texts
	 */
	public function __construct( callable $texts ) {
		$this->texts = $texts;
	}

	/**
	 * Label new and changed blocks with the original text and the machine translation record of a proposal's parts.
	 *
	 * @param array<int, mixed> $parts       The payload's parts.
	 * @param string            $source_lang The original's language name; '' (a viewer who may not read it) shows no original.
	 * @return self
	 */
	public function with_parts( array $parts, string $source_lang ): self {
		$this->source_lang = $source_lang;
		$this->parts       = [];

		foreach ( $parts as $part ) {
			if ( ! is_array( $part ) || '' === Scalar::str( $part['proposed'] ?? '' ) ) {
				continue;
			}

			$this->parts[] = [
				'proposed' => Scalar::str( $part['proposed'] ?? '' ),
				'original' => trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( Scalar::str( $part['source'] ?? '' ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ),
				'machine'  => true === ( $part['machine'] ?? null ),
			];
		}

		return $this;
	}

	/**
	 * The unlabelled parts whose proposed text a block's markup holds, in order: their "Original" lines and whether
	 * machine translation wrote any of them.
	 *
	 * @param string $markup The block's proposed markup.
	 * @return array{0: list<string>, 1: bool}
	 */
	private function notes_for( string $markup ): array {
		$lines   = [];
		$machine = false;

		foreach ( $this->parts as $i => $part ) {
			if ( isset( $this->used[ $i ] ) || ( ! str_contains( $markup, $part['proposed'] ) && ! str_contains( $markup, esc_attr( $part['proposed'] ) ) ) ) {
				continue;
			}

			$this->used[ $i ] = true;
			$machine          = $machine || $part['machine'];

			if ( '' !== $this->source_lang && '' !== $part['original'] ) {
				/* translators: 1: the original's language name, 2: the original's text. */
				$lines[] = sprintf( __( 'Original (%1$s): %2$s', 'perflocale' ), $this->source_lang, $part['original'] );
			}
		}

		return [ $lines, $machine ];
	}

	/**
	 * The section: heading, then the comparison (or the text diff with a note when blocks cannot be compared).
	 * Prints nothing when both contents are the same. Without $visual the Code list shows alone and no editor asset loads.
	 *
	 * @param string $before   Earlier content.
	 * @param string $now      Later content.
	 * @param string $before_t Title of the earlier side ('' = "Before").
	 * @param string $now_t    Title of the later side ('' = "Now").
	 * @param bool   $visual   Whether the Visual tab may show the blocks.
	 * @return void
	 */
	public function render( string $before, string $now, string $before_t = '', string $now_t = '', bool $visual = true ): void {
		if ( $before === $now ) {
			return;
		}

		echo '<h2>' . esc_html__( 'Content', 'perflocale' ) . '</h2>';

		$before_t = '' === $before_t ? __( 'Before', 'perflocale' ) : $before_t;
		$now_t    = '' === $now_t ? __( 'Now', 'perflocale' ) : $now_t;
		$result   = BlockCompare::compare( $before, $now );
		$note     = self::mode_note( $result['mode'] );

		if ( '' !== $note ) {
			echo '<p class="description">' . esc_html( $note ) . '</p>';
			( $this->texts )( $before, $now, $before_t, $now_t );

			return;
		}

		$counts = self::counts( $result['rows'] );

		if ( [] === array_filter( $counts ) ) {
			echo '<p class="description">' . esc_html__( 'No visible difference.', 'perflocale' ) . '</p>';

			return;
		}

		echo '<p class="perflocale-review-blocks__summary">' . esc_html( self::summary( $counts ) ) . '</p>';

		if ( ! $visual ) {
			echo '<p class="description">' . esc_html__( 'Only the code is shown: this update holds markup your account would not store. The code shows it exactly.', 'perflocale' ) . '</p>';
			echo '<div class="perflocale-review-blocks">';
			$this->used = [];
			$this->code( $result['rows'], $before_t, $now_t );
			echo '</div>';

			return;
		}

		$rows = $this->visual_rows( $result['rows'] );

		echo '<div class="perflocale-review-blocks" data-perflocale-review-blocks="' . esc_attr( Assets::attr_json( $rows ) ) . '" data-perflocale-review-left="' . esc_attr( $before_t ) . '" data-perflocale-review-right="' . esc_attr( $now_t ) . '">';
		echo '<div class="perflocale-review-blocks__tabs" role="tablist" aria-label="' . esc_attr__( 'How to show the content', 'perflocale' ) . '" hidden>';
		echo '<button type="button" class="perflocale-review-blocks__tab" role="tab" id="' . esc_attr( self::TAB_VISUAL ) . '" aria-controls="' . esc_attr( self::PANEL_VISUAL ) . '" aria-selected="true">' . esc_html__( 'Visual', 'perflocale' ) . '</button>';
		echo '<button type="button" class="perflocale-review-blocks__tab" role="tab" id="' . esc_attr( self::TAB_CODE ) . '" aria-controls="' . esc_attr( self::PANEL_CODE ) . '" aria-selected="false" tabindex="-1">' . esc_html__( 'Code', 'perflocale' ) . '</button>';
		echo '</div>';
		echo '<div class="perflocale-review-blocks__panel" id="' . esc_attr( self::PANEL_VISUAL ) . '" role="tabpanel" aria-labelledby="' . esc_attr( self::TAB_VISUAL ) . '" tabindex="0" hidden></div>';
		echo '<div class="perflocale-review-blocks__panel" id="' . esc_attr( self::PANEL_CODE ) . '" role="tabpanel" aria-labelledby="' . esc_attr( self::TAB_CODE ) . '">';
		$this->used = [];
		$this->code( $result['rows'], $before_t, $now_t );
		echo '</div></div>';

		self::enqueue();
	}

	/**
	 * Whether a proposal may show in the block preview: stored by this viewer exactly as proposed (the save chain
	 * removes nothing) and not flagged for added code. The preview runs the blocks' editor code in this admin page.
	 *
	 * @param string             $proposed The proposed content.
	 * @param mixed              $stored   What this viewer's save would store (SaveProbe::stored()), null when unknown.
	 * @param array<int, string> $flags    The change's flags.
	 * @return bool
	 */
	public static function previewable( string $proposed, mixed $stored, array $flags ): bool {
		return is_string( $stored ) && $stored === $proposed && ! in_array( 'unsafe_markup', $flags, true );
	}

	/**
	 * The note shown instead of the block comparison; '' when blocks are compared.
	 *
	 * @param string $mode Result mode.
	 * @return string
	 */
	public static function mode_note( string $mode ): string {
		switch ( $mode ) {
			case BlockCompare::MODE_CLASSIC:
				return __( 'This content has no blocks, so it is compared line by line.', 'perflocale' );
			case BlockCompare::MODE_UNREADABLE:
				return __( 'This content could not be split into blocks, so it is compared line by line.', 'perflocale' );
			case BlockCompare::MODE_TOO_LARGE:
				return __( 'This content is too large to compare block by block here, so it is compared line by line.', 'perflocale' );
			default:
				return '';
		}
	}

	/**
	 * Top-level rows per state.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows.
	 * @return array{added: int, changed: int, removed: int}
	 */
	public static function counts( array $rows ): array {
		$out = [
			'added'   => 0,
			'changed' => 0,
			'removed' => 0,
		];

		foreach ( $rows as $row ) {
			$status = $row['status'] ?? '';

			if ( is_string( $status ) && isset( $out[ $status ] ) ) {
				++$out[ $status ];
			}
		}

		return $out;
	}

	/**
	 * The summary line, one part per non-zero count.
	 *
	 * @param array{added: int, changed: int, removed: int} $counts Counts.
	 * @return string
	 */
	public static function summary( array $counts ): string {
		$parts = [];

		if ( $counts['added'] > 0 ) {
			/* translators: %d: number of blocks */
			$parts[] = sprintf( _n( '%d block added', '%d blocks added', $counts['added'], 'perflocale' ), $counts['added'] );
		}

		if ( $counts['changed'] > 0 ) {
			/* translators: %d: number of blocks */
			$parts[] = sprintf( _n( '%d block changed', '%d blocks changed', $counts['changed'], 'perflocale' ), $counts['changed'] );
		}

		if ( $counts['removed'] > 0 ) {
			/* translators: %d: number of blocks */
			$parts[] = sprintf( _n( '%d block removed', '%d blocks removed', $counts['removed'], 'perflocale' ), $counts['removed'] );
		}

		return implode( ', ', $parts ) . '.';
	}

	/**
	 * The Visual tab's data: top-level rows, a run of unchanged blocks as one group; each other row names the anchor
	 * of its entry in the Code tab (numbered as code() numbers them).
	 *
	 * @param array<int, array<string, mixed>> $rows Rows.
	 * @return list<array<string, mixed>>
	 */
	public function visual_rows( array $rows ): array {
		$out        = [];
		$same       = [];
		$next       = $this->anchor;
		$this->used = [];

		foreach ( $rows as $row ) {
			if ( BlockCompare::SAME === $row['status'] ) {
				$same[] = self::with_texts(
					[
						'l' => self::label( $row['name'] ?? null ),
						'n' => $row['now'],
					],
					[ 'nt' => $row['now'] ]
				);
				continue;
			}

			if ( [] !== $same ) {
				$out[] = self::same_group( $same );
				$same  = [];
			}

			[ $originals, $machine ] = BlockCompare::REMOVED === $row['status'] ? [ [], false ] : $this->notes_for( Scalar::str( $row['now'] ?? '' ) );

			$out[] = self::with_texts(
				[
					's'  => $row['status'],
					'l'  => self::label( $row['name'] ?? null ),
					'b'  => $row['before'],
					'n'  => $row['now'],
					'id' => self::anchor_id( $next ),
					'o'  => $originals,
					'm'  => $machine,
				],
				[
					'bt' => $row['before'],
					'nt' => $row['now'],
				]
			);
			$next += 1 + self::anchors_inside( $row );
		}

		if ( [] !== $same ) {
			$out[] = self::same_group( $same );
		}

		return $out;
	}

	/**
	 * The plain text the Visual tab shows for a block from another plugin (its editor script is not loaded here, so the
	 * preview cannot draw it): the markup's text, cut to TEXT_CHARS characters; null when it holds only core blocks.
	 *
	 * @param mixed $markup Block markup, or null for a missing side.
	 * @return string|null
	 */
	public static function text_preview( mixed $markup ): ?string {
		if ( ! is_string( $markup ) || ! preg_match( '/<!--\s+wp:(?!core\/)[a-z][a-z0-9_-]*\//', $markup ) ) {
			return null;
		}

		// A space at block-level tags keeps "quick delivery.</p><cite>Anna" two words.
		$spaced = preg_replace( '#<(/?(?:p|div|li|ul|ol|h[1-6]|cite|blockquote|figure|figcaption|table|tr|td|th|section|br)\b)#i', ' <$1', $markup ) ?? $markup;
		$text   = html_entity_decode( wp_strip_all_tags( $spaced ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = trim( preg_replace( '/\s+/u', ' ', $text ) ?? (string) preg_replace( '/\s+/', ' ', $text ) );

		// Invalid UTF-8 fails the /u match: a byte cut then, never the whole text.
		if ( 1 === preg_match( '/^.{' . self::TEXT_CHARS . '}(?=.)/us', $text, $m ) ) {
			return $m[0] . '...';
		}

		return strlen( $text ) > 4 * self::TEXT_CHARS ? substr( $text, 0, 4 * self::TEXT_CHARS ) . '...' : $text;
	}

	/**
	 * A Visual row with the text previews of its sides that hold a block from another plugin.
	 *
	 * @param array<string, mixed> $item    The row.
	 * @param array<string, mixed> $markups Key => that side's markup.
	 * @return array<string, mixed>
	 */
	private static function with_texts( array $item, array $markups ): array {
		foreach ( $markups as $key => $markup ) {
			$text = self::text_preview( $markup );

			if ( null !== $text ) {
				$item[ $key ] = $text;
			}
		}

		return $item;
	}

	/**
	 * A group of unchanged blocks with its button text.
	 *
	 * @param list<array<string, mixed>> $items Blocks.
	 * @return array<string, mixed>
	 */
	private static function same_group( array $items ): array {
		$n = count( $items );

		return [
			's'     => BlockCompare::SAME,
			/* translators: %d: number of blocks */
			't'     => sprintf( _n( 'Show %d block that did not change', 'Show %d blocks that did not change', $n, 'perflocale' ), $n ),
			'items' => $items,
		];
	}

	/**
	 * Anchors code() gives the changed rows inside a row.
	 *
	 * @param array<mixed> $row Row.
	 * @return int
	 */
	private static function anchors_inside( array $row ): int {
		$n = 0;

		foreach ( is_array( $row['children'] ?? null ) ? $row['children'] : [] as $child ) {
			if ( is_array( $child ) && BlockCompare::SAME !== ( $child['status'] ?? '' ) ) {
				$n += 1 + self::anchors_inside( $child );
			}
		}

		return $n;
	}

	/**
	 * The id of a block entry in the Code tab.
	 *
	 * @param int $n Anchor number.
	 * @return string
	 */
	private static function anchor_id( int $n ): string {
		return 'perflocale-review-block-' . $n;
	}

	/**
	 * Links to the editor; a '' URL is left out.
	 *
	 * @param array<string, string> $links Label => URL.
	 * @return void
	 */
	public static function links( array $links ): void {
		$links = array_filter( $links );

		if ( [] === $links ) {
			return;
		}

		echo '<p class="perflocale-review-blocks__links">';

		foreach ( $links as $label => $url ) {
			echo '<a class="button" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a> ';
		}

		echo '</p>';
	}

	/**
	 * A block's name for people: its registered title, else its name without the prefix ("core/pull-quote": "Pull quote");
	 * HTML outside blocks is classic content.
	 *
	 * @param mixed $name Block name or null.
	 * @return string
	 */
	public static function label( mixed $name ): string {
		if ( ! is_string( $name ) || '' === $name ) {
			return __( 'Classic content', 'perflocale' );
		}

		$type = class_exists( '\WP_Block_Type_Registry' ) ? \WP_Block_Type_Registry::get_instance()->get_registered( $name ) : null;

		$title = null === $type ? '' : $type->title;

		if ( '' !== $title ) {
			return $title;
		}

		$short = substr( $name, (int) strrpos( '/' . $name, '/' ) );

		return ucfirst( str_replace( [ '-', '_' ], ' ', '' !== $short ? $short : $name ) );
	}

	/**
	 * The Code tab: one entry per block, unchanged runs folded, a changed container with its inner blocks.
	 *
	 * @param array<mixed> $rows     Rows.
	 * @param string       $before_t Title of the earlier side.
	 * @param string       $now_t    Title of the later side.
	 * @return void
	 */
	private function code( array $rows, string $before_t, string $now_t ): void {
		echo '<ol class="perflocale-review-blocks__list">';
		$same = [];

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			if ( BlockCompare::SAME === $row['status'] ) {
				$same[] = $row;
				continue;
			}

			self::same_run( $same );
			$same = [];
			$this->entry( $row, $before_t, $now_t );
		}

		self::same_run( $same );
		echo '</ol>';
	}

	/**
	 * The "Original (language): text" lines under a block.
	 *
	 * @param list<string> $lines Lines.
	 * @return void
	 */
	private static function originals( array $lines ): void {
		foreach ( $lines as $line ) {
			echo '<p class="perflocale-review-block__original">' . esc_html( $line ) . '</p>';
		}
	}

	/**
	 * A folded run of unchanged blocks.
	 *
	 * @param array<int, array<mixed>> $rows Rows.
	 * @return void
	 */
	private static function same_run( array $rows ): void {
		$n = count( $rows );

		if ( 0 === $n ) {
			return;
		}

		/* translators: %d: number of blocks */
		echo '<li class="perflocale-review-block is-same"><details><summary>' . esc_html( sprintf( _n( '%d block did not change', '%d blocks did not change', $n, 'perflocale' ), $n ) ) . '</summary>';

		foreach ( $rows as $row ) {
			echo '<p class="perflocale-review-block__name">' . esc_html( self::label( $row['name'] ?? null ) ) . '</p>';
			echo '<pre class="perflocale-review-block__code">' . esc_html( trim( Scalar::str( $row['now'] ?? '' ) ) ) . '</pre>';
		}

		echo '</details></li>';
	}

	/**
	 * One added, removed or changed block.
	 *
	 * @param array<mixed> $row      Row.
	 * @param string       $before_t Title of the earlier side.
	 * @param string       $now_t    Title of the later side.
	 * @return void
	 */
	private function entry( array $row, string $before_t, string $now_t ): void {
		$status = Scalar::str( $row['status'] ?? '' );
		$badges = [
			BlockCompare::ADDED   => __( 'New', 'perflocale' ),
			BlockCompare::REMOVED => __( 'Removed', 'perflocale' ),
			BlockCompare::CHANGED => __( 'Changed', 'perflocale' ),
		];

		$before   = Scalar::str( $row['before'] ?? '' );
		$now      = Scalar::str( $row['now'] ?? '' );
		$children = is_array( $row['children'] ?? null ) ? $row['children'] : [];

		// A changed container leaves its parts to the blocks inside it.
		[ $originals, $machine ] = BlockCompare::REMOVED === $status || ( BlockCompare::CHANGED === $status && [] !== $children ) ? [ [], false ] : $this->notes_for( $now );

		echo '<li class="perflocale-review-block is-' . esc_attr( $status ) . '" id="' . esc_attr( self::anchor_id( $this->anchor++ ) ) . '" tabindex="-1">';
		echo '<p class="perflocale-review-block__head"><span class="perflocale-review-badge is-' . esc_attr( $status ) . '">' . esc_html( $badges[ $status ] ?? $status ) . '</span> ';

		if ( $machine ) {
			echo '<span class="perflocale-review-badge is-machine">' . esc_html__( 'Machine translated', 'perflocale' ) . '</span> ';
		}

		echo '<span class="perflocale-review-block__name">' . esc_html( self::label( $row['name'] ?? null ) ) . '</span></p>';

		if ( BlockCompare::ADDED === $status || BlockCompare::REMOVED === $status ) {
			echo '<pre class="perflocale-review-block__code">' . esc_html( trim( BlockCompare::ADDED === $status ? $now : $before ) ) . '</pre>';
			self::originals( $originals );
			echo '</li>';

			return;
		}

		if ( [] === $children ) {
			( $this->texts )( trim( $before ), trim( $now ), $before_t, $now_t );
			self::originals( $originals );
			echo '</li>';

			return;
		}

		$own = is_array( $row['own'] ?? null ) ? $row['own'] : null;

		if ( null !== $own ) {
			echo '<p class="description">' . esc_html__( 'Changes to the block itself, without the blocks inside it:', 'perflocale' ) . '</p>';
			( $this->texts )( trim( Scalar::str( $own[0] ?? '' ) ), trim( Scalar::str( $own[1] ?? '' ) ), $before_t, $now_t );
		}

		$this->code( $children, $before_t, $now_t );
		echo '</li>';
	}

	/**
	 * The Visual tab's script, the editor packages and styles it uses, the preview's editor settings and its texts.
	 *
	 * The settings context names this screen and holds no post, as core's widgets screen: a post context tells other
	 * plugins the block editor opened that post (Classic Editor then stores its editor choice on a page view).
	 *
	 * @return void
	 */
	private static function enqueue(): void {
		$settings = function_exists( 'get_block_editor_settings' ) && class_exists( '\WP_Block_Editor_Context' )
			? get_block_editor_settings( [], new \WP_Block_Editor_Context( [ 'name' => self::EDITOR_CONTEXT ] ) )
			: [];

		Assets::enqueue_script( self::SCRIPT, 'review-visual.js', [ 'wp-blocks', 'wp-block-editor', 'wp-block-library', 'wp-format-library', 'wp-element', 'wp-data', 'wp-components' ] );

		foreach ( [ 'wp-components', 'wp-block-editor', 'wp-format-library' ] as $style ) {
			wp_enqueue_style( $style );
		}

		wp_localize_script(
			self::SCRIPT,
			'perflocaleReviewVisual',
			[
				'settings' => array_intersect_key( $settings, array_flip( self::EDITOR_SETTINGS ) ),
				'i18n'     => [
					'before'  => __( 'Before', 'perflocale' ),
					'now'     => __( 'Now', 'perflocale' ),
					'added'   => __( 'New', 'perflocale' ),
					'removed' => __( 'Removed', 'perflocale' ),
					'changed' => __( 'Changed', 'perflocale' ),
					'missing' => __( 'Not in this version', 'perflocale' ),
					'code'    => __( 'Show the changes in the code', 'perflocale' ),
					'hide'    => __( 'Hide the blocks that did not change', 'perflocale' ),
					'failed'  => __( 'This block cannot be shown here. The Code tab shows it.', 'perflocale' ),
					'asText'  => __( 'Shown as text: a block from another plugin cannot be previewed here. The editor shows it.', 'perflocale' ),
					'noText'  => __( 'This block has no text.', 'perflocale' ),
					'machine' => __( 'Machine translated', 'perflocale' ),
				],
			]
		);
	}
}
