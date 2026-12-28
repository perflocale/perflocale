<?php
/**
 * Dashboard, new layout.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin\View;

use PerfLocale\Admin\Assets;
use PerfLocale\Admin\LanguageLabel;
use PerfLocale\Admin\Pages\DashboardPage;
use PerfLocale\Admin\PluginNav;
use PerfLocale\Admin\PostGate;
use PerfLocale\Helper;
use PerfLocale\Plugin;
use PerfLocale\Settings;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * "Needs attention", per-language progress, per-type counts and the site tools, from the numbers the WordPress Dashboard widget shows too.
 */
final class DashboardView {

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Plugin settings.
	 */
	public function __construct( private readonly Settings $settings ) {}

	/**
	 * Renders the page.
	 *
	 * @return void
	 */
	public function render(): void {
		$plugin    = Plugin::get_instance();
		$lang_repo = $plugin->lang_repo();

		$languages    = $lang_repo->get_active();
		$post_types   = $this->settings->get_translatable_post_types();
		$default_lang = $lang_repo->get_default();
		$default_id   = $default_lang ? Ui::int_of( $default_lang, 'id' ) : 0;
		$targets      = array_values( array_filter( $languages, static fn( $l ) => $default_lang && Ui::str_of( $l, 'slug' ) !== Ui::str_of( $default_lang, 'slug' ) ) );

		$snapshot = NeedsItems::snapshot( $default_id, array_map( static fn( $l ) => Ui::int_of( $l, 'id' ), $targets ), $post_types, true );
		$model    = $snapshot['failed'] ? null : WidgetView::model( $snapshot, array_map( static fn( $l ) => Ui::int_of( $l, 'id' ), $targets ), Ui::status_gate() );

		[ 'source' => $source_counts, 'matrix' => $matrix ] = $snapshot;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notice = isset( $_GET['perflocale_notice'] ) && is_string( $_GET['perflocale_notice'] ) ? sanitize_key( wp_unslash( $_GET['perflocale_notice'] ) ) : '';

		echo '<div class="wrap perflocale-ui perflocale-ui-dashboard">';
		echo Ui::header( __( 'PerfLocale', 'perflocale' ), trim( self::summary( $languages, $default_lang, $post_types, null === $model ? [] : $source_counts ) . ' ' . self::overall( $model ?? [] ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.

		if ( 'cache_cleared' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Plugin cache cleared successfully.', 'perflocale' ) . '</p></div>';
		} elseif ( 'cache_not_cleared' === $notice ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'The plugin cache was not cleared completely because of a database error. Try again.', 'perflocale' ) . '</p></div>';
		} elseif ( 'permalinks_flushed' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Permalinks refreshed successfully.', 'perflocale' ) . '</p></div>';
		}

		PluginNav::render();

		if ( [] === $languages ) {
			echo '<div class="notice notice-warning inline"><p>';
			$text = sprintf(
				/* translators: %s: URL to languages page */
				__( 'No active languages found. <a href="%s">Add a language</a> to get started.', 'perflocale' ),
				esc_url( Ui::page_url( 'perflocale-languages', [ 'action' => 'add' ] ) )
			);
			echo wp_kses( $text, current_user_can( 'perflocale_manage_languages' ) ? 'post' : [] );
			echo '</p></div></div>';
			return;
		}

		echo '<div class="perflocale-ui-cols">';
		echo '<div class="perflocale-ui-main">';
		echo Ui::needs_list( Ui::needs_title(), NeedsItems::rows( $snapshot, $languages, $post_types ), 'perflocale-ui-needs', '', NeedsItems::tip( $snapshot ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
		$this->render_languages( $languages, $default_lang, $targets, $model );

		if ( null !== $model ) {
			$this->render_types( $post_types, $default_lang, $targets, $source_counts, $matrix );
		}

		echo '</div><aside class="perflocale-ui-aside" aria-label="' . esc_attr__( 'Site tools', 'perflocale' ) . '">';
		$this->render_tools();
		echo '</aside></div></div>';
	}

	/**
	 * "120 of 200 translations published (60%). 3 published but outdated."; '' with nothing to translate.
	 *
	 * @param array<string, mixed> $model WidgetView::model().
	 * @return string
	 */
	private static function overall( array $model ): string {
		if ( Ui::int_of( $model, 'target' ) <= 0 ) {
			return '';
		}

		$live = Ui::int_of( $model, 'live_outdated' );
		$text = sprintf(
			/* translators: 1: published translation count, 2: total expected translations, 3: percentage */
			__( '%1$s of %2$s translations published (%3$d%%).', 'perflocale' ),
			number_format_i18n( Ui::int_of( $model, 'published' ) ),
			number_format_i18n( Ui::int_of( $model, 'target' ) ),
			Ui::int_of( $model, 'percent' )
		);

		/* translators: %s: number of published translations marked Outdated */
		return $live > 0 ? $text . ' ' . sprintf( _n( '%s published but outdated.', '%s published but outdated.', $live, 'perflocale' ), number_format_i18n( $live ) ) : $text;
	}

	/**
	 * "3 languages · 24 Pages and 6 Posts in English, the default language."
	 *
	 * @param array<int, object> $languages     Active languages.
	 * @param object|null        $default_lang       Default language.
	 * @param array<int, string> $post_types    Translatable post types.
	 * @param array<string, int> $source_counts Published source items per type.
	 * @return string
	 */
	private static function summary( array $languages, ?object $default_lang, array $post_types, array $source_counts ): string {
		$parts = [];

		foreach ( $post_types as $pt ) {
			$pto = get_post_type_object( $pt );
			$n   = (int) ( $source_counts[ $pt ] ?? 0 );

			if ( $pto && $n > 0 ) {
				/* translators: 1: item count, 2: post type name (e.g. "Pages") */
				$parts[] = sprintf( _x( '%1$s %2$s', 'content count, e.g. "4 Pages"', 'perflocale' ), number_format_i18n( $n ), Ui::str_of( $pto->labels, 1 === $n ? 'singular_name' : 'name' ) );
			}
		}

		/* translators: %s: number of languages */
		$line = sprintf( _n( '%s language', '%s languages', count( $languages ), 'perflocale' ), number_format_i18n( count( $languages ) ) );

		if ( [] !== $parts && $default_lang ) {
			$line .= ' · ' . sprintf(
				/* translators: 1: list of content counts, 2: default language name */
				__( '%1$s in %2$s, the default language.', 'perflocale' ),
				wp_sprintf( '%l', $parts ),
				LanguageLabel::get( $default_lang )
			);
		}

		return $line;
	}

	/**
	 * The Languages card: progress per target language and the next step; names only when nothing could be counted.
	 *
	 * @param array<int, object>                                                     $languages    Active languages.
	 * @param object|null                                                            $default_lang Default language.
	 * @param array<int, object>                                                     $targets      Non-default languages.
	 * @param array{source: int, langs: array<int, array<string, int>>}|null $model        WidgetView::model().
	 * @return void
	 */
	private function render_languages( array $languages, ?object $default_lang, array $targets, ?array $model ): void {
		$total = $model['source'] ?? 0;

		echo Ui::card_open( __( 'Languages', 'perflocale' ), 'perflocale-ui-langs' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
		echo '<div class="perflocale-ui-langgrid">';

		foreach ( $languages as $lang ) {
			$is_default = $default_lang && Ui::str_of( $lang, 'slug' ) === Ui::str_of( $default_lang, 'slug' );

			if ( ! $is_default && ! in_array( $lang, $targets, true ) ) {
				continue;
			}

			$code = Helper::format_locale_as_bcp47( '' !== Ui::str_of( $lang, 'locale' ) ? Ui::str_of( $lang, 'locale' ) : Ui::str_of( $lang, 'slug' ) );
			$edit = Ui::open_url(
				'perflocale-languages',
				[
					'action'      => 'edit',
					'language_id' => Ui::int_of( $lang, 'id' ),
				]
			);
			echo '<div class="perflocale-ui-langgrid__name"><strong>' . self::flag( $lang ) . Ui::link( $edit, LanguageLabel::name_html( $lang ), 'perflocale-ui-langname' ) . '</strong>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside.
			echo '<span class="perflocale-ui-muted">' . esc_html( $is_default ? sprintf( /* translators: %s: locale code */ __( 'Default · %s', 'perflocale' ), $code ) : $code ) . '</span></div>';

			if ( $is_default ) {
				echo '<div class="perflocale-ui-langgrid__progress perflocale-ui-muted">' . esc_html__( 'The source of every translation.', 'perflocale' ) . '</div>';
				echo '<div class="perflocale-ui-langgrid__action">' . ( '' !== $edit ? Ui::link( $edit, esc_html__( 'Edit language', 'perflocale' ) ) : '' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
				continue;
			}

			$sum = $model['langs'][ Ui::int_of( $lang, 'id' ) ] ?? null;

			if ( null === $sum ) {
				echo '<div class="perflocale-ui-langgrid__progress"></div><div class="perflocale-ui-langgrid__action"></div>';
				continue;
			}

			$pct     = $sum['percent'];
			$missing = $sum['missing'];
			/* translators: 1: published translations, 2: source items, 3: percentage */
			$caption = sprintf( __( '%1$s of %2$s published (%3$d%%)', 'perflocale' ), number_format_i18n( $sum['published'] ), number_format_i18n( $total ), $pct );

			if ( $sum['hidden'] ) {
				echo '<div class="perflocale-ui-langgrid__progress">' . Ui::progress( $pct, $caption ) . '</div><div class="perflocale-ui-langgrid__action"></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
				continue;
			}

			$slug = Ui::str_of( $lang, 'slug' );
			/* translators: %s: number of drafts */
			$detail = Ui::counted_link( $sum['draft'], sprintf( _n( '%s draft', '%s drafts', $sum['draft'], 'perflocale' ), number_format_i18n( $sum['draft'] ) ), $slug, 'draft' );
			// All of them published: "published but outdated" below says it, for the same list.
			$same = Ui::all_live( $sum );

			if ( ! $same ) {
				/* translators: %s: number of outdated translations */
				$detail .= ' · ' . Ui::counted_link( $sum['needs_update'], sprintf( __( '%s outdated', 'perflocale' ), number_format_i18n( $sum['needs_update'] ) ), $slug, 'needs_update' );
			}

			if ( $sum['pending'] > 0 ) {
				/* translators: %s: number of translations pending review */
				$detail .= ' · ' . Ui::counted_link( $sum['pending'], sprintf( __( '%s pending review', 'perflocale' ), number_format_i18n( $sum['pending'] ) ), $slug, 'pending' );
			}

			// The pill at the end of a row without missing ones says it already.
			$live = $same && 0 === $missing ? '' : Ui::live_outdated_link( $sum['published_outdated'], $slug );

			echo '<div class="perflocale-ui-langgrid__progress">' . Ui::progress( $pct, $caption, '', $detail . ( '' !== $live ? ' · ' . $live : '' ), $sum['published'] > 0 ? Ui::counted_url( $slug, 'published' ) : '' ) . '</div><div class="perflocale-ui-langgrid__action">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.

			if ( $missing > 0 ) {
				/* translators: %s: number of missing translations */
				$text = sprintf( _n( '%s translation is missing', '%s translations are missing', $missing, 'perflocale' ), number_format_i18n( $missing ) );
				echo Ui::counted_link( $missing, $text, $slug, 'empty' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
			} else {
				// The widget's pills: "Up to date" only with nothing outdated, drafted or pending.
				echo WidgetView::pills( $sum, $slug ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
			}

			echo '</div>';
		}

		echo '</div><div class="perflocale-ui-card__foot">';
		echo esc_html__( 'Published translations (outdated included) out of all published content in the default language.', 'perflocale' );

		if ( current_user_can( 'perflocale_manage_languages' ) ) {
			echo ' ' . Ui::link( Ui::page_url( 'perflocale-languages' ), esc_html__( 'Manage languages', 'perflocale' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
		}

		echo '</div>';
		echo Ui::card_close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup.
	}

	/**
	 * The "By content type" card: one row per type with content, the default language first, then each target.
	 *
	 * @param array<int, string>                                 $post_types    Translatable post types.
	 * @param object|null                                        $default_lang  Default language.
	 * @param array<int, object>                                 $targets       Non-default languages.
	 * @param array<string, int>                                 $source_counts Published source items per type.
	 * @param array<int, array<string, array<string, int|null>>> $matrix        Status counts.
	 * @return void
	 */
	private function render_types( array $post_types, ?object $default_lang, array $targets, array $source_counts, array $matrix ): void {
		$types = array_values( array_filter( $post_types, static fn( $pt ) => ( $source_counts[ $pt ] ?? 0 ) > 0 && get_post_type_object( $pt ) ) );

		if ( [] === $targets || [] === $types ) {
			echo Ui::card_open( __( 'By content type', 'perflocale' ), 'perflocale-ui-types' ) . '<div class="perflocale-ui-card__body"><p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
			echo esc_html(
				[] === $targets
					? __( 'Only one language is set up, so there is nothing to compare progress against yet. Add a second language and per-language progress appears here.', 'perflocale' )
					: __( 'No published content to translate yet. Once you publish posts or pages in the default language, per-language progress appears here.', 'perflocale' )
			);
			echo '</p></div>' . Ui::card_close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup.
			return;
		}

		$default = $default_lang ? [ $default_lang ] : [];

		echo Ui::card_open( __( 'By content type', 'perflocale' ), 'perflocale-ui-types' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
		echo '<div class="perflocale-ui-table-wrap"><table class="widefat striped perflocale-stack perflocale-ui-table perflocale-ui-types-table"><thead><tr><th scope="col">' . esc_html__( 'Type', 'perflocale' ) . '</th>';

		foreach ( array_merge( $default, $targets ) as $lang ) {
			echo '<th scope="col">' . LanguageLabel::name_html( $lang ) . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside.
		}

		echo '</tr></thead><tbody>';

		foreach ( $types as $pt ) {
			$pto  = get_post_type_object( $pt );
			$name = esc_html( $pto ? Ui::str_of( $pto->labels, 'name' ) : $pt );
			$list = self::list_url( $pt, $pto );

			echo '<tr><th scope="row">' . ( '' !== $list ? '<a href="' . esc_url( $list ) . '">' . $name . '</a>' : $name ) . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.

			foreach ( $default as $lang ) {
				/* translators: %s: number of published items */
				$text = esc_html( sprintf( __( '%s published', 'perflocale' ), number_format_i18n( $source_counts[ $pt ] ?? 0 ) ) );
				echo '<td data-colname="' . esc_attr( LanguageLabel::get( $lang ) ) . '"><div>' . self::done_link( '' !== $list ? add_query_arg( [ 'post_status' => 'publish', 'perflocale_lang' => Ui::str_of( $lang, 'slug' ) ], $list ) : '', $text, (int) ( $source_counts[ $pt ] ?? 0 ) ) . '</div></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in done_link.
			}

			$show = DashboardPage::may_see_status( $pt );

			foreach ( $targets as $lang ) {
				$c     = (array) ( $matrix[ Ui::int_of( $lang, 'id' ) ][ $pt ] ?? [] );
				$done  = Ui::int_of( $c, 'published' );
				$all   = $source_counts[ $pt ];
				/* translators: 1: published translations, 2: source items, 3: percentage */
				$text  = sprintf( __( '%1$s of %2$s published (%3$d%%)', 'perflocale' ), number_format_i18n( $done ), number_format_i18n( $all ), min( 100, (int) round( $done / $all * 100 ) ) );
				$parts = [ self::done_link( '' !== $list ? Ui::counted_url( Ui::str_of( $lang, 'slug' ), 'published', $pt ) : '', esc_html( $text ), $done ) ];
				$live  = $show ? Ui::live_outdated( Ui::int_of( $c, 'published_outdated' ) ) : '';

				if ( '' !== $live ) {
					$parts[] = self::status_link( $pt, $lang, 'published_outdated', $live, 'perflocale-ui-count perflocale-ui-count--outdated' );
				}

				if ( $show && Ui::int_of( $c, 'draft' ) > 0 ) {
					/* translators: %s: number of drafts */
					$parts[] = self::status_link( $pt, $lang, 'draft', sprintf( _n( '%s draft', '%s drafts', (int) $c['draft'], 'perflocale' ), number_format_i18n( (int) $c['draft'] ) ) );
				}

				if ( $show && Ui::int_of( $c, 'pending' ) > 0 ) {
					/* translators: %s: number of translations pending review */
					$parts[] = self::status_link( $pt, $lang, 'pending', sprintf( __( '%s pending review', 'perflocale' ), number_format_i18n( (int) $c['pending'] ) ) );
				}

				if ( $show && Ui::int_of( $c, 'needs_update' ) > 0 && ! Ui::all_live( $c ) ) {
					/* translators: %s: number of outdated translations */
					$parts[] = self::status_link( $pt, $lang, 'needs_update', sprintf( __( '%s outdated', 'perflocale' ), number_format_i18n( (int) $c['needs_update'] ) ), 'perflocale-ui-count perflocale-ui-count--outdated' );
				}

				echo '<td data-colname="' . esc_attr( LanguageLabel::get( $lang ) ) . '"><div>' . implode( ' · ', $parts ) . '</div></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each part escaped above.
			}

			echo '</tr>';
		}

		echo '</tbody></table></div>' . Ui::card_close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup.
	}

	/**
	 * The right-hand rail: the cache and permalink forms (own POST, nonce per action), shortcuts and resources.
	 *
	 * @return void
	 */
	private function render_tools(): void {
		if ( current_user_can( 'manage_options' ) ) {
			echo Ui::card_open( __( 'Site', 'perflocale' ), 'perflocale-ui-site' ) . '<div class="perflocale-ui-card__body perflocale-ui-actions">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.

			foreach ( [
				'clear_cache'      => [ __( 'Clear PerfLocale cache', 'perflocale' ), __( 'Empties all PerfLocale caches. They are rebuilt automatically on the next page view.', 'perflocale' ) ],
				'flush_permalinks' => [ __( 'Refresh permalinks', 'perflocale' ), __( 'Rebuilds the rewrite rules. Use this if language URLs stop resolving after changing the URL mode.', 'perflocale' ) ],
			] as $action => [ $label, $help ] ) {
				$tip = 'perflocale-ui-tip-' . $action;
				echo '<form method="post" action="' . esc_url( admin_url( 'admin.php?page=perflocale' ) ) . '">';
				PostGate::field( 'dashboard_' . $action );
				echo '<input type="hidden" name="perflocale_dashboard_action" value="' . esc_attr( $action ) . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup.
				echo '<button type="submit" class="button" aria-describedby="' . esc_attr( $tip ) . '">' . esc_html( $label ) . '</button>' . Ui::help_tip( $tip, $help ) . '</form>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
			}

			echo '</div>' . Ui::card_close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup.
			Assets::enqueue_script( 'perflocale-ui-help', 'admin-ui-help.js' );
		}

		$shortcuts = array_filter(
			[
				[ 'perflocale_manage_languages', 'perflocale-languages', 'dashicons-translation', __( 'Manage languages', 'perflocale' ) ],
				[ 'perflocale_manage_translations', 'perflocale-strings', 'dashicons-editor-textcolor', __( 'String translations', 'perflocale' ) ],
				[ 'manage_options', 'perflocale-settings', 'dashicons-admin-generic', __( 'Settings', 'perflocale' ) ],
			],
			static fn( array $s ): bool => current_user_can( $s[0] )
		);

		if ( [] !== $shortcuts ) {
			echo Ui::card_open( __( 'Shortcuts', 'perflocale' ), 'perflocale-ui-shortcuts' ) . '<div class="perflocale-ui-card__body perflocale-ui-links">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.

			foreach ( $shortcuts as [ , $page, $icon, $label ] ) {
				echo '<a href="' . esc_url( Ui::page_url( $page ) ) . '"><span class="dashicons ' . esc_attr( $icon ) . '" aria-hidden="true"></span>' . esc_html( $label ) . '</a>';
			}

			echo '</div>' . Ui::card_close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup.
		}

		echo Ui::card_open( __( 'Resources', 'perflocale' ), 'perflocale-ui-help' ) . '<div class="perflocale-ui-card__body perflocale-ui-links">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
		$links = [
			[ 'https://perflocale.com/docs/', 'dashicons-book-alt', __( 'Documentation', 'perflocale' ) ],
			[ 'https://perflocale.com/features/', 'dashicons-admin-plugins', __( 'All Features', 'perflocale' ) ],
			[ 'https://wordpress.org/support/plugin/perflocale/', 'dashicons-sos', __( 'Support', 'perflocale' ) ],
		];

		// Administrators only: Translators reach this screen too.
		if ( current_user_can( 'manage_options' ) ) {
			$links[] = [ 'https://wordpress.org/support/plugin/perflocale/reviews/', 'dashicons-star-filled perflocale-ui-links__star', __( 'Rate PerfLocale', 'perflocale' ) ];
		}

		foreach ( $links as [ $url, $icon, $label ] ) {
			/* translators: %s: link text, e.g. "Documentation". */
			$named = sprintf( __( '%s (opens in a new window)', 'perflocale' ), $label );
			echo '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener" aria-label="' . esc_attr( $named ) . '"><span class="dashicons ' . esc_attr( $icon ) . '" aria-hidden="true"></span>' . esc_html( $label )
				. '<span class="dashicons dashicons-external perflocale-ui-links__external" aria-hidden="true"></span></a>';
		}

		echo '</div>' . Ui::card_close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup.
	}

	/**
	 * The language's flag, decorative, from the same source as the widget and the list (Helper::get_flag_emoji()).
	 *
	 * @param object $lang Language row.
	 * @return string HTML.
	 */
	private static function flag( object $lang ): string {
		$flag = Helper::get_flag_emoji( $lang );

		return '' !== $flag ? '<span class="perflocale-ui-flag" aria-hidden="true">' . esc_html( $flag ) . '</span>' : '';
	}

	/**
	 * The admin list of a post type, or '' when this user cannot open it.
	 *
	 * @param string      $pt  Post type.
	 * @param object|null $pto Post type object.
	 * @return string
	 */
	private static function list_url( string $pt, ?object $pto ): string {
		$cap = $pto && isset( $pto->cap ) && is_object( $pto->cap ) ? Ui::str_of( $pto->cap, 'edit_posts' ) : '';

		if ( '' === $cap || ! current_user_can( $cap ) ) {
			return '';
		}

		return 'attachment' === $pt ? admin_url( 'upload.php' ) : add_query_arg( [ 'post_type' => $pt ], admin_url( 'edit.php' ) );
	}

	/**
	 * A count linked to the Translations screen filtered to that type, language and status.
	 *
	 * @param string $pt      Post type.
	 * @param object $lang    Language row.
	 * @param string $status  Translations screen status filter.
	 * @param string $text    Plain text.
	 * @param string $classes Link classes, or ''.
	 * @return string HTML.
	 */
	private static function status_link( string $pt, object $lang, string $status, string $text, string $classes = '' ): string {
		return Ui::link( Ui::counted_url( Ui::str_of( $lang, 'slug' ), $status, $pt ), esc_html( $text ), $classes );
	}

	/**
	 * A published count linked in green to its list, or the text alone; a zero count is grey and not linked.
	 *
	 * @param string $url   List URL, or ''.
	 * @param string $html  Escaped text.
	 * @param int    $count The number in the text.
	 * @return string HTML.
	 */
	private static function done_link( string $url, string $html, int $count ): string {
		if ( $count <= 0 ) {
			return '<span class="perflocale-ui-count perflocale-ui-count--zero">' . $html . '</span>';
		}

		return '' !== $url ? Ui::link( $url, $html, 'perflocale-ui-count perflocale-ui-count--done' ) : $html;
	}
}
