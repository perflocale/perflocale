<?php
/**
 * The body of PerfLocale's WordPress Dashboard widget.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin\View;

use PerfLocale\Admin\LanguageLabel;
use PerfLocale\Helper;
use PerfLocale\Plugin;
use PerfLocale\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * "Needs attention" and per-language progress from the numbers the PerfLocale Dashboard shows too (NeedsItems::snapshot()).
 */
final class WidgetView {

	/** Languages listed before "N more". */
	private const MAX_LANGS = 8;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Plugin settings.
	 */
	public function __construct( private readonly Settings $settings ) {}

	/**
	 * Renders the widget body.
	 *
	 * @return void
	 */
	public function render(): void {
		$repo      = Plugin::get_instance()->lang_repo();
		$languages = $repo->get_active();

		echo '<div class="perflocale-ui perflocale-ui-widget">';

		if ( [] === $languages ) {
			echo '<p>' . esc_html__( 'No languages yet. Add one to start serving a multilingual site.', 'perflocale' ) . '</p>';
			echo '<p><a class="button button-primary" href="' . esc_url( Ui::page_url( 'perflocale-languages', [ 'action' => 'add' ] ) ) . '">' . esc_html__( 'Add a language', 'perflocale' ) . '</a></p></div>';
			return;
		}

		$default = $repo->get_default();
		$targets = [];

		foreach ( null !== $default ? $languages : [] as $lang ) {
			if ( empty( $lang->is_default ) && Ui::int_of( $lang, 'id' ) > 0 ) {
				$targets[ Ui::int_of( $lang, 'id' ) ] = $lang;
			}
		}

		// Without a link yet (autoloaded sentinel) or a second language there is nothing to count and nothing is read.
		$snapshot = [] !== $targets && '1' === get_option( 'perflocale_has_any_groups', '' )
			? NeedsItems::snapshot( Ui::int_of( $default, 'id' ), array_keys( $targets ), $this->settings->get_translatable_post_types(), false )
			: null;
		$model    = null === $snapshot || $snapshot['failed'] ? null : self::model( $snapshot, array_keys( $targets ), Ui::status_gate() );

		echo '<p class="perflocale-ui-summary">' . esc_html( self::summary( count( $languages ), [] !== $targets, $model ) ) . '</p>';

		if ( null !== $snapshot ) {
			if ( null !== $model && $model['target'] > 0 ) {
				echo Ui::progress( $model['percent'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
			}

			echo Ui::needs_list( Ui::needs_title(), NeedsItems::rows( $snapshot, $languages, $this->settings->get_translatable_post_types() ), 'perflocale-ui-widget-needs', 'perflocale-ui-widget__card', NeedsItems::tip( $snapshot ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
		}

		self::render_languages( $languages, $model );

		echo '<div class="perflocale-ui-widget__actions">'
			. '<a class="button button-primary" href="' . esc_url( Ui::page_url( 'perflocale-translations' ) ) . '">' . esc_html__( 'Manage translations', 'perflocale' ) . '</a>'
			. '<a class="button" href="' . esc_url( Ui::page_url( 'perflocale-languages' ) ) . '">' . esc_html__( 'Manage languages', 'perflocale' ) . '</a></div></div>';
	}

	/**
	 * Totals and per-language counts. `hidden` (1) = the user may not see the statuses of a counted type, so only the
	 * published figure of the language is whole.
	 *
	 * @param array{source: array<string, int>, matrix: array<int, array<string, array<string, int>>>} $snapshot NeedsItems::snapshot().
	 * @param array<int, int>                                                                          $lang_ids Target language ids, in display order.
	 * @param callable(string): bool                                                                   $may_see  Ui::status_gate().
	 * @return array{source: int, target: int, published: int, percent: int, live_outdated: int, langs: array<int, array<string, int>>}
	 */
	public static function model( array $snapshot, array $lang_ids, callable $may_see ): array {
		$source = array_sum( $snapshot['source'] );
		$out    = [
			'source'        => $source,
			'target'        => $source * count( $lang_ids ),
			'published'     => 0,
			'percent'       => 0,
			'live_outdated' => 0,
			'langs'         => [],
		];

		foreach ( $lang_ids as $id ) {
			$sum            = Ui::sums( $snapshot['matrix'][ $id ] ?? [], $may_see );
			$sum['missing'] = max( 0, $source - $sum['links'] );
			$sum['hidden']  = (int) ( [] !== array_filter( array_keys( array_filter( $snapshot['source'] ) + ( $snapshot['matrix'][ $id ] ?? [] ) ), static fn( $type ): bool => ! $may_see( (string) $type ) ) );
			$sum['percent'] = $source > 0 ? min( 100, (int) round( $sum['published'] / $source * 100 ) ) : 0;

			$out['published']     += $sum['published'];
			$out['live_outdated'] += $sum['hidden'] ? 0 : $sum['published_outdated'];
			$out['langs'][ $id ]   = $sum;
		}

		$out['percent'] = $out['target'] > 0 ? min( 100, (int) round( $out['published'] / $out['target'] * 100 ) ) : 0;

		return $out;
	}

	/**
	 * "3 languages · 120 of 200 translations published (60%)"; without a count nothing is said about content.
	 *
	 * @param int                       $count       Active languages.
	 * @param bool                      $has_targets Whether there is a language besides the default.
	 * @param array<string, mixed>|null $model       model(), or null when nothing was counted.
	 * @return string
	 */
	private static function summary( int $count, bool $has_targets, ?array $model ): string {
		/* translators: %s: number of languages */
		$line = sprintf( _n( '%s language', '%s languages', $count, 'perflocale' ), number_format_i18n( $count ) );

		if ( ! $has_targets ) {
			return $line . ' · ' . __( 'Add a second language to start tracking translation coverage.', 'perflocale' );
		}

		if ( null === $model ) {
			return $line;
		}

		if ( Ui::int_of( $model, 'target' ) <= 0 ) {
			return $line . ' · ' . __( 'No published content to translate yet.', 'perflocale' );
		}

		$left = Ui::int_of( $model, 'target' ) - Ui::int_of( $model, 'published' );
		/* translators: %s: number of translations not published yet */
		$left = $left > 0 ? ' · ' . sprintf( __( '%s to go', 'perflocale' ), number_format_i18n( $left ) ) : '';

		return $line . ' · ' . sprintf(
			/* translators: 1: published translations, 2: translations needed, 3: percentage */
			__( '%1$s of %2$s translations published (%3$d%%)', 'perflocale' ),
			number_format_i18n( Ui::int_of( $model, 'published' ) ),
			number_format_i18n( Ui::int_of( $model, 'target' ) ),
			Ui::int_of( $model, 'percent' )
		) . $left;
	}

	/**
	 * Every active language with its edit link, the default too; progress and pills where there is something to count.
	 *
	 * @param array<int, object> $languages Active languages in the switcher order.
	 * @param array{source: int, target: int, published: int, percent: int, live_outdated: int, langs: array<int, array<string, int>>}|null $model model(), or null when nothing was counted.
	 * @return void
	 */
	private static function render_languages( array $languages, ?array $model ): void {
		$source = $model['source'] ?? 0;
		$sums   = null !== $model && $source > 0 ? $model['langs'] : [];

		echo Ui::card_open( __( 'Languages', 'perflocale' ), 'perflocale-ui-widget-langs', 'perflocale-ui-widget__card' ) . '<ul class="perflocale-ui-widget__langs">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.

		foreach ( array_slice( $languages, 0, self::MAX_LANGS ) as $lang ) {
			$id   = Ui::int_of( $lang, 'id' );
			$sum  = $sums[ $id ] ?? null;
			$flag = Helper::get_flag_emoji( $lang );
			$url  = Ui::page_url(
				'perflocale-languages',
				[
					'action'      => 'edit',
					'language_id' => $id,
				]
			);

			echo '<li class="perflocale-ui-widget__lang"><div class="perflocale-ui-widget__lang-head">'
				. '<a href="' . esc_url( $url ) . '">' . ( '' !== $flag ? '<span aria-hidden="true">' . esc_html( $flag ) . '</span> ' : '' ) . LanguageLabel::name_html( $lang ) . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside.

			if ( ! empty( $lang->is_default ) ) {
				echo Ui::pill( 'review', __( 'Default', 'perflocale' ) ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
			} elseif ( null === $sum ) {
				echo '</div>';
			} else {
				/* translators: 1: published translations, 2: source items, 3: percentage */
				$caption = sprintf( __( '%1$s of %2$s published (%3$d%%)', 'perflocale' ), number_format_i18n( $sum['published'] ), number_format_i18n( $source ), $sum['percent'] );

				echo '<span class="perflocale-ui-widget__pills">' . ( $sum['hidden'] ? '' : self::pills( $sum, Ui::str_of( $lang, 'slug' ) ) ) . '</span></div>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
					. Ui::progress( $sum['percent'], $caption, '', Ui::live_outdated_link( $sum['hidden'] || Ui::all_live( $sum ) ? 0 : $sum['published_outdated'], Ui::str_of( $lang, 'slug' ) ), ! $sum['hidden'] && $sum['published'] > 0 ? Ui::counted_url( Ui::str_of( $lang, 'slug' ), 'published' ) : '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
			}

			echo '</li>';
		}

		echo '</ul>' . Ui::card_close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup.

		$more = count( $languages ) - self::MAX_LANGS;

		if ( $more > 0 ) {
			/* translators: %s: number of languages not listed */
			echo '<p class="perflocale-ui-muted"><a href="' . esc_url( Ui::page_url( 'perflocale' ) ) . '">' . esc_html( sprintf( _n( '%s more language on the PerfLocale dashboard', '%s more languages on the PerfLocale dashboard', $more, 'perflocale' ), number_format_i18n( $more ) ) ) . '</a></p>';
		}
	}

	/**
	 * A language's pills, each linked to its list: outdated, not started, drafts, pending review; "Up to date" when none.
	 *
	 * @param array<string, int> $sum       model() language row.
	 * @param string             $lang_slug Language slug.
	 * @return string HTML.
	 */
	public static function pills( array $sum, string $lang_slug ): string {
		$html = '';

		if ( $sum['needs_update'] > 0 ) {
			$same = Ui::all_live( $sum );
			/* translators: %s: number of outdated translations */
			$text  = $same ? Ui::live_outdated( $sum['needs_update'] ) : sprintf( __( '%s outdated', 'perflocale' ), number_format_i18n( $sum['needs_update'] ) );
			$html .= Ui::link( Ui::counted_url( $lang_slug, $same ? 'published_outdated' : 'needs_update' ), Ui::pill( 'outdated', $text ) );
		}

		if ( $sum['missing'] > 0 ) {
			/* translators: %s: number of translations not started */
			$html .= Ui::link( Ui::counted_url( $lang_slug, 'empty' ), Ui::pill( 'missing', sprintf( __( '%s not started', 'perflocale' ), number_format_i18n( $sum['missing'] ) ) ) );
		}

		if ( $sum['draft'] > 0 ) {
			/* translators: %s: number of drafts */
			$html .= Ui::link( Ui::counted_url( $lang_slug, 'draft' ), Ui::pill( 'missing', sprintf( _n( '%s draft', '%s drafts', $sum['draft'], 'perflocale' ), number_format_i18n( $sum['draft'] ) ) ) );
		}

		if ( $sum['pending'] > 0 ) {
			/* translators: %s: number of translations pending review */
			$html .= Ui::link( Ui::counted_url( $lang_slug, 'pending' ), Ui::pill( 'review', sprintf( __( '%s pending review', 'perflocale' ), number_format_i18n( $sum['pending'] ) ) ) );
		}

		return '' !== $html ? $html : Ui::pill( 'done', __( 'Up to date', 'perflocale' ) );
	}
}
