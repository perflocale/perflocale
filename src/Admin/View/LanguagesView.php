<?php
/**
 * The Languages screen: the list table, the add/edit form and the set-default and delete confirmations.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin\View;

use PerfLocale\Admin\LanguageLabel;
use PerfLocale\Admin\LanguagePacks;
use PerfLocale\Admin\Pages\ConfirmPage;
use PerfLocale\Admin\Pages\LanguagesPage;
use PerfLocale\Admin\PluginNav;
use PerfLocale\Admin\PostGate;
use PerfLocale\Helper;
use PerfLocale\Plugin;
use PerfLocale\Settings;
use PerfLocale\Util\LanguageForm;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Markup only: data and notices are LanguagesPage's, the handlers AdminForms'. Each acting button is its own POST form (PostGate nonce).
 *
 * @phpstan-import-type Packs from LanguagesPage
 * @phpstan-import-type Page from ConfirmPage
 */
final class LanguagesView {

	/** Languages list URL. */
	private const LIST = 'admin.php?page=perflocale-languages';

	private readonly \PerfLocale\Database\Repository\LanguageRepository $repo;

	private readonly Settings $settings;

	/**
	 * Constructor.
	 *
	 * @param LanguagesPage $page Data and notices of the screen.
	 */
	public function __construct( private readonly LanguagesPage $page ) {
		$plugin         = Plugin::get_instance();
		$this->repo     = $plugin->lang_repo();
		$this->settings = $plugin->settings();
	}

	/**
	 * Renders the screen for this request's action.
	 *
	 * @return void
	 */
	public function render(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Screen routing only.
		$action = isset( $_GET['action'] ) && is_string( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : 'list';

		match ( $action ) {
			'add'     => $this->render_form( null ),
			'edit'    => $this->render_form( $this->page->get_edit_language() ),
			'delete'  => $this->render_delete( $this->page->get_edit_language() ),
			'default' => $this->render_set_default( $this->page->get_edit_language() ),
			'off'     => $this->render_turn_off( $this->page->get_edit_language() ),
			default   => $this->render_list(),
		};
	}

	/**
	 * A URL of this screen; it keeps the list page the request came from, so every way back leads there.
	 *
	 * @param array<string, int|string> $args Query args.
	 * @return string
	 */
	private static function url( array $args = [] ): string {
		$paged = (int) \PerfLocale\Util\Scalar::query_int( 'paged' );

		return Ui::page_url( 'perflocale-languages', $args + ( $paged > 1 ? [ 'paged' => $paged ] : [] ) );
	}

	/**
	 * One acting button: its own POST form with the operation's PostGate nonce bound to the language.
	 *
	 * @param string               $op     PostGate operation.
	 * @param int                  $id     Language ID.
	 * @param string               $action Form action URL.
	 * @param array<string,string> $fields Body fields besides the nonce.
	 * @param string               $label  Escaped button content.
	 * @param string               $class  Button classes.
	 * @param array{text?: string, title?: string, button?: string} $ask Confirm dialog: question, title and button; [] for none.
	 * @param bool                 $danger Whether the question is about something that cannot be undone.
	 * @param string               $form   Form classes, or ''.
	 * @return string
	 */
	private static function post_button( string $op, int $id, string $action, array $fields, string $label, string $class, array $ask = [], bool $danger = false, string $form = '' ): string {
		$html = '<form method="post" action="' . esc_url( $action ) . '"' . ( '' !== $form ? ' class="' . esc_attr( $form ) . '"' : '' ) . '>';

		foreach ( $fields as $name => $value ) {
			$html .= '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}

		ob_start();
		PostGate::field( $op, $id );
		$html .= (string) ob_get_clean();

		return $html
			. '<button type="submit" class="' . esc_attr( $class ) . '"' . ( [] !== $ask ? ( $danger ? ' data-perflocale-danger data-perflocale-confirm="' : ' data-perflocale-confirm="' ) . esc_attr( $ask['text'] ?? '' ) . '" data-perflocale-confirm-title="' . esc_attr( $ask['title'] ?? '' ) . '" data-perflocale-confirm-button="' . esc_attr( $ask['button'] ?? '' ) . '"' : '' ) . '>' . $label . '</button></form>';
	}

	/**
	 * A button label with the language for screen readers: "Turn off<span> German</span>".
	 *
	 * @param string $text Visible text.
	 * @param string $name Language name.
	 * @return string Escaped HTML.
	 */
	private static function label( string $text, string $name ): string {
		return esc_html( $text ) . '<span class="screen-reader-text"> ' . esc_html( $name ) . '</span>';
	}

	/**
	 * The Turn off or Turn on button of a language.
	 *
	 * @param object $language Language row.
	 * @param string $class    Button classes.
	 * @param string $text     Visible text, or '' for "Turn off" / "Turn on".
	 * @param array{text?: string, title?: string, button?: string} $ask As in post_button(); without a script the button is hidden then.
	 * @return string
	 */
	private static function toggle_button( object $language, string $class, string $text = '', array $ask = [] ): string {
		$id = Ui::int_of( $language, 'id' );
		$on = empty( $language->is_active );
		$op = $on ? 'language_on' : 'language_off';

		$label = '' !== $text ? esc_html( $text ) : self::label( $on ? __( 'Turn on', 'perflocale' ) : __( 'Turn off', 'perflocale' ), LanguageLabel::get( $language ) );

		return self::post_button( $op, $id, admin_url( self::LIST ), [ 'action' => $op, 'language_id' => (string) $id ], $label, $class, $ask, false, [] !== $ask ? 'hide-if-no-js' : '' );
	}

	/**
	 * The list's header: title, Add New and the summary line.
	 *
	 * @param string $title   Title.
	 * @param string $summary Summary, or ''.
	 * @param bool   $add     Whether to show Add New.
	 * @return string
	 */
	private static function head( string $title, string $summary, bool $add ): string {
		$html = '<div class="perflocale-ui-head"><h1 class="wp-heading-inline">' . esc_html( $title ) . '</h1>';

		if ( $add ) {
			$html .= ' <a href="' . esc_url( self::url( [ 'action' => 'add' ] ) ) . '" class="page-title-action">' . esc_html__( 'Add New', 'perflocale' ) . '</a>';
		}

		if ( '' !== $summary ) {
			$html .= '<p class="perflocale-ui-summary">' . esc_html( $summary ) . '</p>';
		}

		return $html . '</div><hr class="wp-header-end">';
	}

	/**
	 * "6 languages, 5 of them active. Default: English. Addresses use subfolders, with no prefix for English."
	 *
	 * @param array<int, object> $all     All languages.
	 * @param object|null        $default Default language.
	 * @return string
	 */
	private function summary( array $all, ?object $default ): string {
		$total  = count( $all );
		$active = count( array_filter( $all, static fn( object $l ): bool => ! empty( $l->is_active ) ) );
		$name   = null !== $default ? LanguageLabel::get( $default ) : '';

		/* translators: 1: number of languages, 2: number of active languages. */
		$text = 1 === $total ? __( '1 language.', 'perflocale' ) : sprintf( _n( '%1$s language, %2$s of them active.', '%1$s languages, %2$s of them active.', $total, 'perflocale' ), number_format_i18n( $total ), number_format_i18n( $active ) );

		if ( '' !== $name ) {
			/* translators: %s: language name. */
			$text .= ' ' . sprintf( __( 'Default: %s.', 'perflocale' ), $name );
		}

		$mode = $this->settings->get_url_mode();

		if ( 'subdirectory' === $mode ) {
			$text .= ' ' . ( '' !== $name && $this->settings->hide_default_prefix()
				/* translators: %s: default language name. */
				? sprintf( __( 'Addresses use subfolders, with no prefix for %s.', 'perflocale' ), $name )
				: __( 'Addresses use subfolders.', 'perflocale' ) );
		} elseif ( 'subdomain' === $mode ) {
			$text .= ' ' . __( 'Addresses use subdomains.', 'perflocale' );
		} elseif ( 'domain' === $mode ) {
			$text .= ' ' . __( 'Each language has its own domain.', 'perflocale' );
		} else {
			$text .= ' ' . __( 'Addresses add the language as a query parameter.', 'perflocale' );
		}

		return $text;
	}

	/**
	 * A language's home address without the scheme ("example.com/de/"), from the URL settings; '' when it has none.
	 * Display only: routing is never read here.
	 *
	 * @param object      $language Language row.
	 * @param object|null $default  Default language.
	 * @return string
	 */
	private function address( object $language, ?object $default ): string {
		$home       = wp_parse_url( home_url( '/' ) );
		$host       = is_array( $home ) ? (string) ( $home['host'] ?? '' ) . ( isset( $home['port'] ) ? ':' . (int) $home['port'] : '' ) : '';
		$path       = is_array( $home ) ? trailingslashit( (string) ( $home['path'] ?? '/' ) ) : '/';
		$is_default = null !== $default && Ui::int_of( $default, 'id' ) === Ui::int_of( $language, 'id' );
		$prefix     = $this->settings->get_url_prefix( $language );

		switch ( $this->settings->get_url_mode() ) {
			case 'subdomain':
				return ( $is_default ? '' : Ui::str_of( $language, 'slug' ) . '.' ) . $host . $path;

			case 'domain':
				$domain = $this->settings->get_language_domain( Ui::str_of( $language, 'slug' ) );

				return '' !== $domain ? $domain . $path : ( $is_default ? $host . $path : '' );

			case 'query':
				return $host . $path . ( $is_default ? '' : '?' . \PerfLocale\Router\UrlConverter::query_var() . '=' . $prefix );

			default:
				return $host . $path . ( $is_default && $this->settings->hide_default_prefix() ? '' : $prefix . '/' );
		}
	}

	/**
	 * Needs attention rows: missing WordPress language packs (grouped), packs ready on Updates, bare-slug tip.
	 *
	 * @param array<int, object> $languages This page's languages.
	 * @param array<int, object> $all       All languages.
	 * @param array              $packs     LanguagesPage::language_packs().
	 * @return array<int, array<string, mixed>>
	 * @phpstan-param Packs $packs
	 */
	private function needs_rows( array $languages, array $all, array $packs ): array {
		$can     = current_user_can( 'install_languages' );
		$missing = [];
		$rows    = [];

		foreach ( $languages as $language ) {
			$locale = isset( $language->locale ) && is_string( $language->locale ) ? $language->locale : '';
			$found  = $packs['locales'][ $locale ] ?? null;

			if ( null === $found ) {
				continue;
			}

			if ( LanguagePacks::MISSING === $found['core'] ) {
				$missing[] = LanguageLabel::get( $language );
			}

			$ready = $this->page->pack_kinds( LanguagePacks::OFFERED === $found['core'], $found['offered'] );

			if ( '' !== $ready ) {
				$rows[] = [
					'tone' => 'review',
					'pill' => __( 'Updates', 'perflocale' ),
					/* translators: 1: language name, 2: kinds of packs, e.g. "WordPress, 2 plugins". */
					'text' => sprintf( __( '%1$s: translations for %2$s are ready to install.', 'perflocale' ), LanguageLabel::get( $language ), wp_strip_all_tags( $ready ) ),
					'url'  => $can ? LanguagePacks::updates_url() : '',
					'link' => __( 'Open Dashboard → Updates', 'perflocale' ),
				];
			}
		}

		if ( [] !== $missing ) {
			array_unshift(
				$rows,
				[
					'tone'  => 'outdated',
					'count' => count( $missing ),
					/* translators: %s: list of language names. */
					'text'  => sprintf( _n( '%s has no WordPress language pack, so WordPress\'s own text (buttons, messages, dates) shows in English for it.', '%s have no WordPress language pack, so WordPress\'s own text (buttons, messages, dates) shows in English for them.', count( $missing ), 'perflocale' ), wp_sprintf( '%l', $missing ) ),
					'extra' => $can ? __( 'To install one, choose it as Site Language, save, then set the Site Language back.', 'perflocale' ) : '',
					'url'   => $can ? admin_url( 'options-general.php' ) : '',
					'link'  => __( 'Open Settings → General', 'perflocale' ),
				]
			);
		}

		$bare = LanguageForm::detect_bare_languages_with_region_siblings( $all );

		if ( [] !== $bare ) {
			$pairs = array_map( static fn( array $row ): string => Ui::str_of( $row['language'], 'slug' ) . ' → ' . Ui::str_of( $row, 'suggested' ) . ( empty( $row['language']->is_default ) ? '' : ' ' . __( '(default)', 'perflocale' ) ), $bare );
			$rows[] = [
				'tone'  => 'missing',
				'pill'  => __( 'Tip', 'perflocale' ),
				'text'  => __( 'Some active languages use bare slugs while others are region-qualified, which produces uneven badges and weaker hreflang. Consider renaming for visual symmetry:', 'perflocale' ),
				'extra' => wp_sprintf( '%l', $pairs ),
				'url'   => self::url( [ 'action' => 'add' ] ),
				'link'  => __( 'Renaming is offered when you next add a region-qualified language.', 'perflocale' ),
			];
		}

		return $rows;
	}

	/**
	 * The status pills of a row: Active or Inactive, then its language pack state.
	 *
	 * @param object $language Language row.
	 * @param array  $packs    LanguagesPage::language_packs().
	 * @return string
	 * @phpstan-param Packs $packs
	 */
	private function status_pills( object $language, array $packs ): string {
		$html   = empty( $language->is_active ) ? Ui::pill( 'missing', __( 'Inactive', 'perflocale' ) ) : Ui::pill( 'done', __( 'Active', 'perflocale' ) );
		$locale = isset( $language->locale ) && is_string( $language->locale ) ? $language->locale : '';
		$found  = $packs['locales'][ $locale ] ?? null;

		if ( null !== $found && LanguagePacks::MISSING === $found['core'] ) {
			$html .= Ui::pill( 'outdated', __( 'No language pack', 'perflocale' ) );
		} elseif ( null !== $found && ( LanguagePacks::OFFERED === $found['core'] || [] !== $found['offered'] ) ) {
			$html .= Ui::pill( 'review', __( 'Updates ready', 'perflocale' ) );
		}

		return '<div class="perflocale-ui-pills">' . $html . '</div>';
	}

	/**
	 * The Language cell: flag, name (link to Edit), Default pill and the native name.
	 *
	 * @param object $language Language row.
	 * @param string $edit     Edit URL.
	 * @return string
	 */
	private static function language_cell( object $language, string $edit ): string {
		$flag   = Helper::get_flag_emoji( $language );
		$native = isset( $language->native_name ) && is_string( $language->native_name ) ? $language->native_name : '';
		$locale = str_replace( '_', '-', Ui::str_of( $language, 'locale' ) );
		$dir    = 'rtl' === Ui::str_of( $language, 'text_direction' ) ? 'rtl' : 'ltr';

		return '<div class="perflocale-ui-lang">'
			. ( '' !== $flag ? '<span class="perflocale-ui-lang__flag" aria-hidden="true">' . esc_html( $flag ) . '</span>' : '' )
			. '<div><a class="perflocale-ui-langname" href="' . esc_url( $edit ) . '">' . LanguageLabel::name_html( $language ) . '</a>'
			. ( ! empty( $language->is_default ) ? ' ' . Ui::pill( 'review', __( 'Default', 'perflocale' ) ) : '' )
			. ( '' !== $native ? '<br><bdi class="perflocale-ui-lang__native" lang="' . esc_attr( $locale ) . '" dir="' . esc_attr( $dir ) . '">' . esc_html( $native ) . '</bdi>' : '' )
			. '</div></div>';
	}

	/**
	 * The Order cell: the drag handle and, on small screens, up and down buttons (languages-reorder.js).
	 *
	 * @param string $name Language name.
	 * @return string
	 */
	private static function order_cell( string $name ): string {
		$dot  = static fn( int $x, int $y ): string => '<circle cx="' . $x . '" cy="' . $y . '" r="1.2" fill="currentColor"/>';
		$grip = '<svg width="10" height="16" viewBox="0 0 10 16" fill="none" aria-hidden="true">' . $dot( 2, 3 ) . $dot( 8, 3 ) . $dot( 2, 8 ) . $dot( 8, 8 ) . $dot( 2, 13 ) . $dot( 8, 13 ) . '</svg>';
		$move = static fn( string $dir, string $label, string $path ): string => '<button type="button" class="perflocale-lang-item__move-btn" data-perflocale-move="' . $dir . '" aria-label="' . esc_attr( $label ) . '"><svg width="12" height="12" viewBox="0 0 12 12" fill="none" aria-hidden="true"><path d="' . $path . '" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg></button>';
		$hint = __( 'Drag, or press arrow up/down, to reorder', 'perflocale' );

		return '<td class="perflocale-ui-order"><button type="button" class="perflocale-lang-item__handle" aria-label="' . esc_attr( $hint ) . '" title="' . esc_attr( $hint ) . '">' . $grip . '</button>'
			/* translators: %s: language name */
			. '<div class="perflocale-lang-item__move">' . $move( 'up', sprintf( __( 'Move %s up', 'perflocale' ), $name ), 'M2.5 7.5L6 4L9.5 7.5' )
			/* translators: %s: language name */
			. $move( 'down', sprintf( __( 'Move %s down', 'perflocale' ), $name ), 'M2.5 4.5L6 8L9.5 4.5' ) . '</div></td>';
	}

	/**
	 * The Actions cell. The default language has Edit only (its Turn off, Delete and Set as default are refused).
	 * Set as default and Delete open a confirmation; Turn off asks in a dialog, without a script on its own page.
	 *
	 * @param object $language Language row.
	 * @param string $edit     Edit URL.
	 * @return string
	 */
	private function actions_cell( object $language, string $edit ): string {
		$id   = Ui::int_of( $language, 'id' );
		$name = LanguageLabel::get( $language );
		$html = '<a class="button button-small" href="' . esc_url( $edit ) . '">' . self::label( __( 'Edit', 'perflocale' ), $name ) . '</a>';

		if ( empty( $language->is_default ) ) {
			if ( ! empty( $language->is_active ) ) {
				$html .= '<a class="button button-small" href="' . esc_url( self::url( [ 'action' => 'default', 'language_id' => $id ] ) ) . '">' . self::label( __( 'Set as default', 'perflocale' ), $name ) . '</a>';
			} else {
				// Shown disabled, not hidden: set_default() refuses an inactive language.
				$html .= '<button type="button" class="button button-small" disabled title="' . esc_attr__( 'Turn this language on before making it the default.', 'perflocale' ) . '">' . self::label( __( 'Set as default', 'perflocale' ), $name ) . '</button>';
			}

			if ( ! empty( $language->is_active ) ) {
				// The dialog says what render_turn_off() says without a script.
				$ask   = [
					'text'   => $this->page->routing_loss_warning( $language, false ),
					/* translators: %s: language name. */
					'title'  => sprintf( __( 'Turn off %s?', 'perflocale' ), $name ),
					/* translators: %s: language name. */
					'button' => sprintf( __( 'Turn off %s, keep translations', 'perflocale' ), $name ),
				];
				$html .= self::toggle_button( $language, 'button button-small', '', $ask );
				$html .= '<span class="hide-if-js"><a class="button button-small" href="' . esc_url( self::url( [ 'action' => 'off', 'language_id' => $id ] ) ) . '">' . self::label( __( 'Turn off', 'perflocale' ), $name ) . '</a></span>';
			} else {
				$html .= self::toggle_button( $language, 'button button-small' );
			}

			$html .= '<a class="button button-small perflocale-ui-danger" href="' . esc_url( self::url( [ 'action' => 'delete', 'language_id' => $id ] ) ) . '">' . self::label( __( 'Delete', 'perflocale' ), $name ) . '</a>';
		}

		return '<td class="perflocale-ui-langactions"><div class="perflocale-ui-inline-actions">' . $html . '</div></td>';
	}

	/**
	 * The requested list page, 1 to $pages.
	 *
	 * @param int $pages Pages.
	 * @return int
	 */
	private static function paged( int $pages ): int {
		return min( $pages, max( 1, (int) \PerfLocale\Util\Scalar::query_int( 'paged' ) ) );
	}

	/**
	 * The list: Needs attention, then the table with one row per language.
	 *
	 * @param string $notice A toggle notice code to show under the heading, or ''.
	 * @return void
	 */
	private function render_list( string $notice = '' ): void {
		$all      = $this->repo->find_all();
		$total    = count( $all );
		$per_page = $this->page->get_per_page();
		$pages    = max( 1, (int) ceil( $total / $per_page ) );
		$paged     = self::paged( $pages );
		$offset    = ( $paged - 1 ) * $per_page;
		$languages = array_slice( $all, $offset, $per_page );
		$packs     = $this->page->language_packs( $languages );
		$default   = null;

		foreach ( $all as $language ) {
			if ( ! empty( $language->is_default ) ) {
				$default = $language;
			}
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Notice code only.
		$message = isset( $_GET['message'] ) && is_string( $_GET['message'] ) ? sanitize_text_field( wp_unslash( $_GET['message'] ) ) : '';

		echo '<div class="wrap perflocale-ui perflocale-ui-languages">';
		echo self::head( __( 'Languages', 'perflocale' ), [] !== $all ? $this->summary( $all, $default ) : '', true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in head().
		$this->page->render_admin_notice( $message );

		if ( '' !== $notice ) {
			echo LanguagesPage::toggle_notice( $notice, '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in toggle_notice().
		}

		PluginNav::render();

		if ( [] === $all ) {
			echo Ui::card_open( '' ) . '<div class="perflocale-ui-card__body"><p>' . esc_html__( 'No languages configured yet. Add your first language to get started.', 'perflocale' ) . '</p><p><a class="button button-primary" href="' . esc_url( self::url( [ 'action' => 'add' ] ) ) . '">' . esc_html__( 'Add New', 'perflocale' ) . '</a></p></div>' . Ui::card_close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped here and in Ui.
			echo '</div>';
			return;
		}

		echo '<div class="perflocale-ui-main">';
		$needs = $this->needs_rows( $languages, $all, $packs );

		if ( [] !== $needs ) {
			echo Ui::needs_list( Ui::needs_title(), $needs, 'perflocale-ui-needs' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
		}

		echo Ui::card_open( __( 'Languages', 'perflocale' ), 'perflocale-ui-langs', 'perflocale-ui-langtable' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
		echo '<div class="perflocale-ui-table-wrap"><table class="widefat striped perflocale-ui-table"><thead><tr>'
			. '<th scope="col" class="perflocale-ui-order"><span class="screen-reader-text">' . esc_html__( 'Order', 'perflocale' ) . '</span></th>'
			. '<th scope="col">' . esc_html__( 'Language', 'perflocale' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Slug', 'perflocale' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Locale', 'perflocale' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Address', 'perflocale' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Text direction', 'perflocale' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Status', 'perflocale' ) . '</th>'
			. '<th scope="col" class="perflocale-ui-langactions">' . esc_html__( 'Actions', 'perflocale' ) . '</th>'
			. '</tr></thead><tbody data-perflocale-reorderable data-offset="' . esc_attr( (string) $offset ) . '">';

		foreach ( $languages as $language ) {
			$edit    = self::url( [ 'action' => 'edit', 'language_id' => Ui::int_of( $language, 'id' ) ] );
			$address = $this->address( $language, $default );

			echo '<tr class="perflocale-lang-item' . ( empty( $language->is_active ) ? ' is-inactive' : '' ) . '" data-language-id="' . esc_attr( (string) Ui::int_of( $language, 'id' ) ) . '">'
				. self::order_cell( LanguageLabel::get( $language ) ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in order_cell().
				. '<td class="perflocale-ui-langcell">' . self::language_cell( $language, $edit ) . '</td>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in language_cell().
				. '<td class="perflocale-ui-langslug" data-label="' . esc_attr__( 'Slug', 'perflocale' ) . '"><code>' . esc_html( Ui::str_of( $language, 'slug' ) ) . '</code></td>'
				. '<td class="perflocale-ui-langlocale" data-label="' . esc_attr__( 'Locale', 'perflocale' ) . '"><code>' . esc_html( Ui::str_of( $language, 'locale' ) ) . '</code></td>'
				. '<td class="perflocale-ui-langaddr" data-label="' . esc_attr__( 'Address', 'perflocale' ) . '">' . ( '' !== $address ? '<code class="perflocale-ui-addr">' . esc_html( $address ) . '</code>' : '<span class="perflocale-ui-muted">' . esc_html__( 'No domain set', 'perflocale' ) . '</span>' ) . '</td>'
				. '<td class="perflocale-ui-langdir" data-label="' . esc_attr__( 'Text direction', 'perflocale' ) . '">' . ( 'rtl' === Ui::str_of( $language, 'text_direction' ) ? esc_html__( 'Right to left', 'perflocale' ) : esc_html__( 'Left to right', 'perflocale' ) ) . '</td>'
				. '<td class="perflocale-ui-langstatus" data-label="' . esc_attr__( 'Status', 'perflocale' ) . '">' . $this->status_pills( $language, $packs ) . '</td>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
				. $this->actions_cell( $language, $edit ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in actions_cell().
				. '</tr>';
		}

		echo '</tbody></table></div>';
		echo Ui::pagination( $total, $paged, $pages, 'paged', self::url() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
		echo '<div class="perflocale-ui-card__foot perflocale-ui-langfoot"><p>' . esc_html__( 'The default language cannot be turned off or deleted. Set another language as default first.', 'perflocale' ) . '</p>'
			. '<p class="perflocale-ui-langhint">' . esc_html__( 'Drag a row, or use the arrow keys on its handle, to change the order in the language switcher.', 'perflocale' ) . '</p>'
			. '<p class="perflocale-lang-list__status" aria-live="polite" data-perflocale-reorder-status></p></div>';
		echo Ui::card_close() . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup.
	}

	/**
	 * The delete confirmation: what the delete removes, then Cancel, Turn off (active only) and Delete, each a POST.
	 * The default language never gets here: the list with the refusal notice instead.
	 *
	 * @param object|null $language Language row, or null when not found.
	 * @return void
	 */
	private function render_delete( ?object $language ): void {
		if ( null === $language || ! current_user_can( 'perflocale_manage_languages' ) ) {
			$this->render_list();
			return;
		}

		if ( ! empty( $language->is_default ) ) {
			$this->render_list( 'default_refused' );
			return;
		}

		$id       = Ui::int_of( $language, 'id' );
		$name     = LanguageLabel::get( $language );
		$counts   = $this->repo->count_cascade( $id );
		$total    = (int) array_sum( $counts ?? [] );
		$blockers = $this->repo->delete_blockers( $id );
		$blocked  = null === $counts || ! is_array( $blockers ) || [] !== $blockers['posts'];
		$labels   = [
			'translation_links'   => __( 'Translation links (posts and terms lose their link to the other languages; the posts themselves stay)', 'perflocale' ),
			'translation_groups'  => __( 'Translation groups left empty', 'perflocale' ),
			'string_translations' => __( 'String translations', 'perflocale' ),
			'slug_translations'   => __( 'Slug translations', 'perflocale' ),
		];

		echo '<div class="wrap perflocale-ui perflocale-ui-languages">';
		echo self::head( __( 'Languages', 'perflocale' ), '', false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in head().
		PluginNav::render();

		/* translators: %s: language name. */
		echo '<section class="perflocale-ui-card perflocale-ui-confirm" aria-labelledby="perflocale-ui-delete"><h2 class="perflocale-ui-card__title" id="perflocale-ui-delete">' . esc_html( sprintf( __( 'Delete %s?', 'perflocale' ), $name ) ) . ( $blocked ? '' : ' ' . Ui::pill( 'stopped', __( 'Cannot be undone', 'perflocale' ) ) ) . '</h2><div class="perflocale-ui-card__body">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped here and in Ui.

		// What a delete does is said only where one is offered.
		if ( ! $blocked ) {
			/* translators: 1: language name, 2: locale. */
			echo '<p>' . esc_html( sprintf( __( 'This permanently removes %1$s (%2$s) and the rows below. If any step fails, nothing is deleted.', 'perflocale' ), $name, Ui::str_of( $language, 'locale' ) ) ) . '</p>';
			echo '<p>' . esc_html( $this->page->routing_loss_warning( $language, true ) ) . '</p>';
			echo '<p>' . esc_html__( 'The alt texts, captions and descriptions of media in this language are deleted too.', 'perflocale' ) . '</p>';
		}

		if ( null === $blockers || null === $counts ) {
			echo '<p class="perflocale-ui-notice-text">' . esc_html__( 'The content of this language could not be checked, so it cannot be deleted right now. Reload this page to try again.', 'perflocale' ) . '</p>';
		} elseif ( [] !== $blockers['posts'] ) {
			echo '<p><strong>' . esc_html__( 'This language cannot be deleted while it still has content:', 'perflocale' ) . '</strong></p><ul class="ul-disc"><li>' . implode( '</li><li>', $this->page->blocker_links( $language, $blockers['posts'] ) ) . '</li></ul>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in blocker_links().
			echo '<p>' . esc_html__( 'Move these to the Trash first, or deactivate the language instead: an inactive language keeps its translations linked, so shared stock and SKUs keep working.', 'perflocale' ) . '</p>';
		}

		foreach ( null !== $blockers ? LanguagesPage::unlink_notes( $blockers ) : [] as $note ) {
			echo '<p>' . esc_html( $note ) . '</p>';
		}

		if ( ! $blocked ) {
			echo '<table class="widefat striped perflocale-ui-table perflocale-ui-counts"><caption class="screen-reader-text">' . esc_html__( 'Rows that will be permanently deleted', 'perflocale' ) . '</caption><tbody>';

			foreach ( $counts as $key => $count ) {
				echo '<tr><td>' . esc_html( $labels[ $key ] ?? $key ) . '</td><td class="perflocale-ui-num">' . esc_html( number_format_i18n( $count ) ) . '</td></tr>';
			}

			echo '</tbody><tfoot><tr><th scope="row">' . esc_html__( 'Total', 'perflocale' ) . '</th><th class="perflocale-ui-num">' . esc_html( number_format_i18n( $total ) ) . '</th></tr></tfoot></table>';
		}

		if ( ! empty( $language->is_active ) ) {
			/* translators: %s: language name. */
			echo '<p class="perflocale-ui-muted">' . esc_html( sprintf( __( 'To keep the translations, turn %s off instead. Its addresses stop working, and you can turn it on again at any time.', 'perflocale' ), $name ) ) . '</p>';
		} else {
			/* translators: %s: language name. */
			echo '<p class="perflocale-ui-muted">' . esc_html( sprintf( __( '%s is already turned off.', 'perflocale' ), $name ) ) . '</p>';
		}

		echo '</div><div class="perflocale-ui-card__foot"><div class="perflocale-ui-inline-actions"><a class="button" href="' . esc_url( self::url() ) . '">' . esc_html__( 'Cancel', 'perflocale' ) . '</a>';

		if ( ! empty( $language->is_active ) ) {
			/* translators: %s: language name. */
			echo self::toggle_button( $language, 'button', sprintf( __( 'Turn off %s, keep translations', 'perflocale' ), $name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in post_button().
		}

		if ( ! $blocked ) {
			/* translators: 1: language name, 2: formatted row count. */
			$text = sprintf( _n( 'Delete %1$s and %2$s row', 'Delete %1$s and %2$s rows', $total, 'perflocale' ), $name, number_format_i18n( $total ) );
			$ask  = [
				'text'   => __( 'Permanently delete this language and every row listed? This cannot be undone.', 'perflocale' ),
				/* translators: %s: language name. */
				'title'  => sprintf( __( 'Delete %s?', 'perflocale' ), $name ),
				'button' => $text,
			];
			echo self::post_button( 'delete_language', $id, admin_url( self::LIST ), [ 'action' => 'confirm-delete', 'language_id' => (string) $id ], esc_html( $text ), 'button button-primary perflocale-ui-delete', $ask, true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in post_button().
		}

		echo '</div></div>' . Ui::card_close() . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup.
	}

	/**
	 * The Turn off confirmation of a list without a script: the same warning, Cancel first. The default language, an
	 * inactive or a missing one gets the list.
	 *
	 * @param object|null $language Language row, or null when not found.
	 * @return void
	 */
	private function render_turn_off( ?object $language ): void {
		if ( null === $language || ! empty( $language->is_default ) || empty( $language->is_active ) ) {
			$this->render_list();
			return;
		}

		$name = LanguageLabel::get( $language );

		echo '<div class="wrap perflocale-ui perflocale-ui-languages">';
		echo self::head( __( 'Languages', 'perflocale' ), '', false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in head().
		PluginNav::render();

		/* translators: %s: language name. */
		echo '<section class="perflocale-ui-card perflocale-ui-confirm" aria-labelledby="perflocale-ui-off"><h2 class="perflocale-ui-card__title" id="perflocale-ui-off">' . esc_html( sprintf( __( 'Turn off %s?', 'perflocale' ), $name ) ) . '</h2><div class="perflocale-ui-card__body">';
		echo '<p>' . esc_html( $this->page->routing_loss_warning( $language, false ) ) . '</p></div>';
		echo '<div class="perflocale-ui-card__foot"><div class="perflocale-ui-inline-actions"><a class="button" href="' . esc_url( self::url() ) . '">' . esc_html__( 'Cancel', 'perflocale' ) . '</a>';
		/* translators: %s: language name. */
		echo self::toggle_button( $language, 'button button-primary', sprintf( __( 'Turn off %s, keep translations', 'perflocale' ), $name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in post_button().
		echo '</div></div>' . Ui::card_close() . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup.
	}

	/**
	 * The set-default confirmation: ConfirmPage's text, nonce and handler in this screen's card, Cancel first.
	 * The default language or a missing one gets the list.
	 *
	 * @param object|null $language Language row, or null when not found.
	 * @return void
	 */
	private function render_set_default( ?object $language ): void {
		$page = null !== $language && empty( $language->is_default ) ? ConfirmPage::page( 'set_default' ) : null;

		if ( null === $language || null === $page || true !== $page['can'] ) {
			$this->render_list();
			return;
		}

		echo '<div class="wrap perflocale-ui perflocale-ui-languages">';
		echo self::head( __( 'Languages', 'perflocale' ), '', false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in head().
		// After the form's save with "Default language" ticked: what was saved, then the question.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Notice code only.
		$this->page->render_admin_notice( isset( $_GET['message'] ) && is_string( $_GET['message'] ) ? sanitize_key( $_GET['message'] ) : '' );
		PluginNav::render();

		echo '<section class="perflocale-ui-card perflocale-ui-confirm" aria-labelledby="perflocale-ui-default"><h2 class="perflocale-ui-card__title" id="perflocale-ui-default">' . esc_html( $page['lead'] ) . '</h2><div class="perflocale-ui-card__body">';
		echo '<p>' . esc_html( $page['note'] ) . '</p><dl class="perflocale-ui-facts">';

		foreach ( $page['facts'] as $label => $value ) {
			echo '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd>';
		}

		echo '</dl></div><div class="perflocale-ui-card__foot"><div class="perflocale-ui-inline-actions"><a class="button" href="' . esc_url( self::url() ) . '">' . esc_html__( 'Cancel', 'perflocale' ) . '</a>';
		echo self::post_button( 'set_default', Ui::int_of( $language, 'id' ), $page['action'], [], esc_html( $page['button'] ), 'button button-primary' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in post_button().
		echo '</div></div>' . Ui::card_close() . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup.
	}

	/**
	 * The add/edit form: Language and Dates cards, with Status, Language pack, Address and Delete on the right.
	 * AdminForms::process_language_forms() reads its fields and nonce.
	 *
	 * @param object|null $language Language row, or null on add.
	 * @return void
	 */
	private function render_form( ?object $language ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- An edit of a missing id falls back to the list.
		if ( null === $language && isset( $_GET['action'] ) && 'edit' === $_GET['action'] ) {
			$this->render_list();
			return;
		}

		$is_edit = null !== $language;
		$v       = LanguagesPage::form_values( $language );
		$id      = $is_edit ? Ui::int_of( $language, 'id' ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Notice code only.
		$message = isset( $_GET['message'] ) && is_string( $_GET['message'] ) ? sanitize_text_field( wp_unslash( $_GET['message'] ) ) : '';

		echo '<div class="wrap perflocale-ui perflocale-ui-languages">';
		echo self::head( $is_edit ? __( 'Edit Language', 'perflocale' ) : __( 'Add Language', 'perflocale' ), '', false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in head().
		$this->page->render_admin_notice( $message );
		PluginNav::render();

		echo '<p class="perflocale-ui-summary"><a href="' . esc_url( self::url() ) . '">' . esc_html__( '← Languages', 'perflocale' ) . '</a>';

		if ( $is_edit ) {
			echo ' / ' . esc_html( LanguageLabel::flagged( $language ) );
		}

		echo '</p>';

		if ( ! $is_edit ) {
			// The quick select fills the fields below; it sits outside the form so Enter in its search never submits.
			echo Ui::card_open( __( 'Quick select', 'perflocale' ), 'perflocale-ui-quick' ) . '<div class="perflocale-ui-card__body">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
			$this->page->render_quick_select( LanguagesPage::predefined() );
			echo '</div>' . Ui::card_close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup.
		}

		echo '<form method="post" action="' . esc_url( admin_url( self::LIST ) ) . '" class="perflocale-lang-form perflocale-ui-langform" autocomplete="off">';
		// The referer field brings the save back to the page of the list.
		$is_edit ? \PerfLocale\Admin\PostGate::field( 'edit_language', $id ) : \PerfLocale\Admin\PostGate::field( 'add_language' );
		wp_referer_field();
		echo '<input type="hidden" name="perflocale_language_action" value="' . esc_attr( $is_edit ? 'edit' : 'add' ) . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup.

		if ( $is_edit ) {
			echo '<input type="hidden" name="language_id" value="' . esc_attr( (string) $id ) . '">';
		}

		echo '<div class="perflocale-ui-cols"><div class="perflocale-ui-main">';
		$this->render_fields( $v, $language );

		if ( ! $is_edit ) {
			$this->render_rename_nudge( $v['kept_renames'] );
		}

		// Beside the status card on a wide screen, after it on a narrow one (CSS shows one of the two): Save follows every field it saves.
		$save = '<p class="perflocale-ui-inline-actions perflocale-ui-formsave"><button type="submit" name="submit" class="button button-primary">' . esc_html( $is_edit ? __( 'Save Changes', 'perflocale' ) : __( 'Add Language', 'perflocale' ) ) . '</button>'
			. '<a class="button" href="' . esc_url( self::url() ) . '">' . esc_html__( 'Cancel', 'perflocale' ) . '</a></p>';
		echo $save; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
		echo '</div><div class="perflocale-ui-aside">';
		$this->render_status_card( $v, $language );
		echo $save; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.

		if ( $is_edit ) {
			$this->render_side_cards( $language );
		}

		echo '</div></div></form></div>';
	}

	/**
	 * One text field of the form.
	 *
	 * @param string $id       Input id (the preset combobox fills it by id).
	 * @param string $name     Field name.
	 * @param string $label    Label.
	 * @param string $value    Value.
	 * @param array  $attrs    Extra attributes (name => value; true = bare).
	 * @param string $hint     Hint under the field, or ''.
	 * @param string $before   Escaped markup right before the input, inside its box, or ''.
	 * @param string $after    Escaped markup after the hint, or ''.
	 * @return string
	 * @phpstan-param array<string, string|true> $attrs
	 */
	private static function field( string $id, string $name, string $label, string $value, array $attrs, string $hint = '', string $before = '', string $after = '' ): string {
		$required = isset( $attrs['required'] );
		$extra    = '';

		foreach ( $attrs as $key => $val ) {
			$extra .= ' ' . esc_attr( $key ) . ( true === $val ? '' : '="' . esc_attr( $val ) . '"' );
		}

		$hint_id = '' !== $hint ? $id . '-hint' : '';

		return '<div class="perflocale-ui-field"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . ( $required ? ' <span class="required" aria-hidden="true">*</span>' : '' ) . '</label>'
			. ( '' !== $before ? '<span class="perflocale-ui-field__with">' . $before : '' )
			. '<input type="text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"' . $extra . ( '' !== $hint_id ? ' aria-describedby="' . esc_attr( $hint_id ) . '"' : '' ) . ' autocomplete="off">'
			. ( '' !== $before ? '</span>' : '' )
			. ( '' !== $hint ? '<p class="description" id="' . esc_attr( $hint_id ) . '">' . esc_html( $hint ) . '</p>' : '' ) . $after . '</div>';
	}

	/**
	 * The Language and Dates and times cards.
	 *
	 * @param array<string, mixed> $v        LanguagesPage::form_values().
	 * @param object|null          $language Language row, or null on add.
	 * @return void
	 */
	private function render_fields( array $v, ?object $language ): void {
		$str  = static fn( string $key ): string => is_string( $v[ $key ] ?? null ) ? $v[ $key ] : '';
		$req  = [
			'required'      => true,
			'aria-required' => 'true',
		];
		$flag = null !== $language ? Helper::get_flag_emoji( $language ) : '';
		$map  = null === $language ? [ 'data-perflocale-slug-map' => \PerfLocale\Admin\Assets::attr_json( \PerfLocale\Database\Repository\LanguageSlugInput::locale_map() ) ] : [];

		echo Ui::card_open( __( 'Language', 'perflocale' ), 'perflocale-ui-langfields' ) . '<div class="perflocale-ui-card__body perflocale-ui-fields">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in field().
		if ( null !== $language ) {
			foreach ( \PerfLocale\Admin\LanguageFormKeep::COMPARED as $field ) {
				echo '<input type="hidden" name="was[' . esc_attr( $field ) . ']" value="' . esc_attr( \PerfLocale\Admin\LanguageFormKeep::printed( $language, $field ) ) . '">';
			}
		}

		echo self::field( 'perflocale-name', 'name', __( 'English name', 'perflocale' ), $str( 'name' ), $req + [ 'maxlength' => '100', 'placeholder' => 'English' ] );
		echo self::field( 'perflocale-native-name', 'native_name', __( 'Native name', 'perflocale' ), $str( 'native_name' ), $req + [ 'maxlength' => '100', 'placeholder' => 'English' ] );
		echo self::field( 'perflocale-slug', 'slug', __( 'Slug', 'perflocale' ), $str( 'slug' ), $req + [ 'maxlength' => '64', 'placeholder' => 'en' ], __( 'Used in addresses, for example "de" or "fr".', 'perflocale' ) );
		echo self::field( 'perflocale-locale', 'locale', __( 'Locale', 'perflocale' ), $str( 'locale' ), $req + [ 'maxlength' => '20', 'placeholder' => 'en_US' ] + $map, __( 'The WordPress locale, for example "de_DE".', 'perflocale' ) );
		echo self::field( 'perflocale-flag', 'flag', __( 'Flag', 'perflocale' ), $str( 'flag' ), [ 'maxlength' => '10', 'placeholder' => __( 'Auto from locale', 'perflocale' ) ], __( 'Optional. A country code such as "us". Empty uses the region of the locale; a locale without one shows no flag.', 'perflocale' ), '<span id="perflocale-flag-preview" class="perflocale-ui-field__flag" aria-hidden="true">' . esc_html( $flag ) . '</span>', '<p class="description perflocale-ui-field__note" id="perflocale-flag-note" role="status"></p>' );
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
		$dir = 'rtl' === $str( 'text_direction' ) ? 'rtl' : 'ltr';
		echo '<div class="perflocale-ui-field"><label for="perflocale-text-direction">' . esc_html__( 'Text direction', 'perflocale' ) . '</label><select id="perflocale-text-direction" name="text_direction">'
			. '<option value="ltr"' . selected( $dir, 'ltr', false ) . '>' . esc_html__( 'Left to right', 'perflocale' ) . '</option>'
			. '<option value="rtl"' . selected( $dir, 'rtl', false ) . '>' . esc_html__( 'Right to left', 'perflocale' ) . '</option></select></div>';
		echo '</div>' . Ui::card_close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup.

		echo Ui::card_open( __( 'Dates and times', 'perflocale' ), 'perflocale-ui-langdates' ) . '<div class="perflocale-ui-card__body perflocale-ui-fields">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in field().
		echo self::field( 'perflocale-date-format', 'date_format', __( 'Date format', 'perflocale' ), $str( 'date_format' ), [ 'maxlength' => '50', 'placeholder' => \PerfLocale\Util\Scalar::str( get_option( 'date_format', 'F j, Y' ) ) ], __( 'Optional. PHP date format used when rendering dates in this language. Falls back to the site default.', 'perflocale' ) );
		echo self::field( 'perflocale-time-format', 'time_format', __( 'Time format', 'perflocale' ), $str( 'time_format' ), [ 'maxlength' => '50', 'placeholder' => \PerfLocale\Util\Scalar::str( get_option( 'time_format', 'g:i a' ) ) ], __( 'Optional. PHP time format used when rendering times in this language. Falls back to the site default.', 'perflocale' ) );
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</div>' . Ui::card_close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup.
	}

	/**
	 * The add form's rename offer: one checkbox per bare slug with a regional target; JS shows the one the typed slug
	 * starts with (language-rename-hint.js).
	 *
	 * @param array<int, string> $kept Slugs ticked in a refused submit.
	 * @return void
	 */
	private function render_rename_nudge( array $kept ): void {
		$candidates = LanguageForm::bare_language_rename_candidates_for_form( $this->repo->get_active() );

		if ( [] === $candidates ) {
			return;
		}

		foreach ( $candidates as $cand ) {
			$slug   = Ui::str_of( $cand['language'], 'slug' );
			$target = Ui::str_of( $cand, 'suggested' );

			echo '<div class="perflocale-ui-card perflocale-ui-rename" data-perflocale-rename-prefix="' . esc_attr( $slug ) . '" hidden><div class="perflocale-ui-card__body"><label class="perflocale-ui-check">'
				. '<input type="checkbox" name="perflocale_rename[' . esc_attr( $slug ) . ']" value="' . esc_attr( $target ) . '"' . checked( in_array( $slug, $kept, true ), true, false ) . '> <span>'
				/* translators: 1: current bare slug, 2: suggested rename target */
				. sprintf( esc_html__( 'Rename %1$s to %2$s for visual symmetry. Existing %1$s URLs will 301-redirect to %2$s.', 'perflocale' ), '<code>' . esc_html( $slug ) . '</code>', '<code>' . esc_html( $target ) . '</code>' )
				. '</span></label><p class="description">' . esc_html( ! empty( $cand['language']->is_default ) ? __( 'Optional. Skip if your default language is intentionally region-unspecified.', 'perflocale' ) : __( 'Optional. Skip if this language is intentionally region-unspecified.', 'perflocale' ) ) . '</p></div></div>';
		}

		\PerfLocale\Admin\Assets::enqueue_script( 'perflocale-language-rename-hint', 'language-rename-hint.js' );
	}

	/**
	 * The Status card: Active and (on edit) Default. The default language stays active and default here.
	 *
	 * @param array<string, mixed> $v        LanguagesPage::form_values().
	 * @param object|null          $language Language row, or null on add.
	 * @return void
	 */
	private function render_status_card( array $v, ?object $language ): void {
		$is_default = ! empty( $v['is_default'] );

		echo Ui::card_open( __( 'Status', 'perflocale' ), 'perflocale-ui-langstatus' ) . '<div class="perflocale-ui-card__body">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
		echo '<label class="perflocale-ui-check"><input type="checkbox" name="is_active" value="1"' . checked( ! empty( $v['is_active'] ), true, false ) . ( $is_default ? ' disabled' : '' ) . ' aria-describedby="perflocale-ui-active-help"> <span><strong>' . esc_html__( 'Active', 'perflocale' ) . '</strong></span></label>';
		echo '<p class="description" id="perflocale-ui-active-help">' . esc_html__( 'Show this language on the site.', 'perflocale' );

		if ( null !== $language && ! $is_default ) {
			echo ' ' . esc_html( $this->page->routing_loss_warning( $language, false ) );
		}

		echo '</p>';

		// What the box stood on, so that saving writes only a change made here.
		if ( null !== $language && ! $is_default ) {
			echo '<input type="hidden" name="was_active" value="' . esc_attr( empty( $language->is_active ) ? '0' : '1' ) . '">';
		}

		if ( null !== $language ) {
			echo '<hr class="perflocale-ui-sep"><label class="perflocale-ui-check"><input type="checkbox" name="is_default" value="1"' . checked( ! empty( $v['make_default'] ), true, false ) . ( $is_default ? ' disabled' : '' ) . ' aria-describedby="perflocale-ui-default-help"> <span><strong>' . esc_html__( 'Default language', 'perflocale' ) . '</strong></span></label>';
			echo '<p class="description" id="perflocale-ui-default-help">' . esc_html( $is_default ? __( 'This is the default language. The default language cannot be turned off or deleted. Set another language as default first.', 'perflocale' ) : __( 'The main language of the site. New content starts in it.', 'perflocale' ) ) . '</p>';
		}

		echo '</div>' . Ui::card_close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup.
	}

	/**
	 * The edit form's Language pack, Address and Delete cards (Delete not for the default language).
	 *
	 * @param object $language Language row.
	 * @return void
	 */
	private function render_side_cards( object $language ): void {
		$name  = LanguageLabel::get( $language );
		$packs = $this->page->language_packs( [ $language ] );
		$found = $packs['locales'][ Ui::str_of( $language, 'locale' ) ] ?? null;
		$can   = current_user_can( 'install_languages' );

		if ( null !== $found ) {
			echo Ui::card_open( __( 'Language pack', 'perflocale' ), 'perflocale-ui-langpack' ) . '<div class="perflocale-ui-card__body">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.

			if ( LanguagePacks::MISSING === $found['core'] ) {
				echo '<p>' . Ui::pill( 'outdated', __( 'Not installed', 'perflocale' ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
				/* translators: %s: language name. */
				echo '<p>' . esc_html( sprintf( __( 'Without it, WordPress\'s own text shows in English for %s visitors.', 'perflocale' ), $name ) ) . '</p>';

				if ( $can ) {
					echo '<ol><li><a href="' . esc_url( admin_url( 'options-general.php' ) ) . '">' . esc_html__( 'Open Settings → General', 'perflocale' ) . '</a></li>'
						/* translators: %s: language name. */
						. '<li>' . esc_html( sprintf( __( 'Choose %s as Site Language and save.', 'perflocale' ), $name ) ) . '</li>'
						. '<li>' . esc_html__( 'Set the Site Language back and save again.', 'perflocale' ) . '</li></ol>';
				}
			}

			$ready = $this->page->pack_kinds( LanguagePacks::OFFERED === $found['core'], $found['offered'] );

			if ( '' !== $ready ) {
				/* translators: %s: kinds of packs, e.g. "WordPress, 2 plugins". */
				echo '<p>' . Ui::pill( 'review', __( 'Updates ready', 'perflocale' ) ) . ' ' . esc_html( sprintf( __( 'Translations for %s are ready to install.', 'perflocale' ), wp_strip_all_tags( $ready ) ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped here and in Ui.

				if ( $can ) {
					echo '<p><a href="' . esc_url( LanguagePacks::updates_url() ) . '">' . esc_html__( 'Open Dashboard → Updates', 'perflocale' ) . '</a></p>';
				}
			}

			echo '</div>' . Ui::card_close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup.
		}

		$default = $this->repo->get_default();
		$address = $this->address( $language, $default );

		echo Ui::card_open( __( 'Address', 'perflocale' ), 'perflocale-ui-langaddr' ) . '<div class="perflocale-ui-card__body">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
		echo '<p>' . ( '' !== $address ? '<code class="perflocale-ui-addr">' . esc_html( $address ) . '</code>' : '<span class="perflocale-ui-muted">' . esc_html__( 'No domain set', 'perflocale' ) . '</span>' ) . '</p>';

		if ( current_user_can( 'manage_options' ) ) {
			$link = '<a href="' . esc_url( admin_url( 'admin.php?page=perflocale-settings&tab=url-routing' ) ) . '">' . esc_html__( 'Settings → URL & Routing', 'perflocale' ) . '</a>';
			/* translators: %s: link to the URL & Routing settings. */
			echo '<p class="perflocale-ui-muted">' . sprintf( esc_html__( 'Set how addresses look in %s.', 'perflocale' ), $link ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped parts.
		}

		echo '</div>' . Ui::card_close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup.

		if ( empty( $language->is_default ) ) {
			echo Ui::card_open( __( 'Delete language', 'perflocale' ), 'perflocale-ui-langdelete' ) . '<div class="perflocale-ui-card__body">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Ui.
			/* translators: %s: language name. */
			echo '<p>' . esc_html( sprintf( __( 'Removes %s and its translation data. This works only once the language has no content left. To keep its translations, turn it off instead.', 'perflocale' ), $name ) ) . '</p>';
			/* translators: %s: language name. */
			echo '<p><a class="button perflocale-ui-danger" href="' . esc_url( self::url( [ 'action' => 'delete', 'language_id' => Ui::int_of( $language, 'id' ) ] ) ) . '">' . esc_html( sprintf( __( 'Delete %s', 'perflocale' ), $name ) ) . '</a></p>';
			echo '</div>' . Ui::card_close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup.
		}
	}
}
