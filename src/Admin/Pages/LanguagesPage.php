<?php
/**
 * Languages admin page.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin\Pages;

use PerfLocale\Admin\LanguagePacks;
use PerfLocale\Database\Repository\LanguageRepository;
use PerfLocale\Helper;
use PerfLocale\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages the Languages admin page.
 *
 * @phpstan-import-type Item from LanguagePacks
 * @phpstan-type Packs array{locales: array<string, array{core: string, offered: list<Item>}>}
 */
final class LanguagesPage {

	/**
	 * @var LanguageRepository
	 */
	private readonly LanguageRepository $repo;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$plugin     = Plugin::get_instance();
		$cache      = $plugin->get( 'cache' );
		$this->repo = \PerfLocale\Plugin::get_instance()->get( 'lang_repo' );
	}

	/**
	 * Render the languages page (the markup is View\LanguagesView's).
	 *
	 * @return void
	 */
	public function render(): void {
		// AdminController::process_language_forms() handles the forms on admin_init, before output.
		( new \PerfLocale\Admin\View\LanguagesView( $this ) )->render();
	}

	/**
	 * The content that blocks a delete, one entry per post type, linked to its list where that list can show it.
	 *
	 * @param object             $language Language row.
	 * @param array<string, int> $posts    LanguageRepository::delete_blockers()['posts'].
	 * @return array<int, string> Escaped markup.
	 */
	public function blocker_links( object $language, array $posts ): array {
		$translatable = Plugin::get_instance()->settings()->get_translatable_post_types();
		$slug         = \PerfLocale\Util\Scalar::str( \PerfLocale\Util\Scalar::prop( $language, 'slug' ) );
		$links        = [];

		foreach ( $posts as $type => $count ) {
			$text    = esc_html( Helper::post_type_counts_summary( [ $type => $count ] ) );
			$url     = $this->blocker_list_url( (string) $type, $slug, $translatable );
			$links[] = '' !== $url ? '<a href="' . esc_url( $url ) . '">' . $text . '</a>' : $text;
		}

		return $links;
	}

	/**
	 * What a delete unlinks without being stopped by it: terms and media, block templates.
	 *
	 * @param array{posts: array<string, int>, attachments: int, terms: int, templates: int} $blockers LanguageRepository::delete_blockers().
	 * @return array<int, string> Plain sentences.
	 */
	public static function unlink_notes( array $blockers ): array {
		$notes = [];

		if ( $blockers['terms'] > 0 || $blockers['attachments'] > 0 ) {
			$notes[] = sprintf(
				/* translators: 1: number of terms, 2: number of media items. */
				__( 'The delete also unlinks %1$s terms and %2$s media items from their translations. They are kept, and they do not block the delete.', 'perflocale' ),
				number_format_i18n( $blockers['terms'] ),
				number_format_i18n( $blockers['attachments'] )
			);
		}

		if ( $blockers['templates'] > 0 ) {
			$notes[] = sprintf(
				/* translators: %s: number of block theme templates and template parts. */
				_n(
					'The delete also unlinks %s block theme template or template part from its translations. It is kept, and it does not block the delete.',
					'The delete also unlinks %s block theme templates and template parts from their translations. They are kept, and they do not block the delete.',
					$blockers['templates'],
					'perflocale'
				),
				number_format_i18n( $blockers['templates'] )
			);
		}

		return $notes;
	}

	/**
	 * The post list a blocking post type links to, filtered to the language.
	 *
	 * '' when edit.php refuses the type (unregistered or show_ui false) or PostListColumns
	 * would not filter it (not translatable), which would list every language.
	 *
	 * @param string             $type         Post type.
	 * @param string             $lang_slug    Language slug.
	 * @param array<int, string> $translatable Translatable post types.
	 * @return string
	 */
	private function blocker_list_url( string $type, string $lang_slug, array $translatable ): string {
		$type_object = get_post_type_object( $type );

		if ( ! $type_object instanceof \WP_Post_Type || ! $type_object->show_ui || ! in_array( $type, $translatable, true ) ) {
			return '';
		}

		return add_query_arg(
			[
				'post_type'       => $type,
				'perflocale_lang' => $lang_slug,
			],
			admin_url( 'edit.php' )
		);
	}

	/**
	 * Warning shown where a language's URLs are about to stop being routed.
	 *
	 * The wording follows the URL mode and the row's state, and routing is left alone on purpose:
	 * see docs-ai/11-code-rationale.md, "LanguagesPage: routing loss warning".
	 *
	 * @param object $language  Language row being deleted or deactivated.
	 * @param bool   $permanent True on the delete screen, false for the active toggle.
	 * @return string Plain text - escape at the point of output.
	 */
	public function routing_loss_warning( object $language, bool $permanent ): string {
		$settings     = Plugin::get_instance()->get( 'settings' );
		$is_path_mode = $settings->get_url_mode() === 'subdirectory';
		$prefix       = '';

		if ( $is_path_mode ) {
			// The segment sits under home_url()'s path (subfolder install or multisite child), which is
			// what the router strips; PerfLocale's home_url filter skips wp-admin, so it is unprefixed.
			$home_path = (string) ( wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ?? '/' );

			if ( '' === $home_path ) {
				$home_path = '/';
			}

			$prefix = trailingslashit( $home_path ) . $settings->get_url_prefix( $language ) . '/';
		}

		if ( empty( $language->is_active ) ) {
			$lead = $is_path_mode
				/* translators: %s: URL path prefix, e.g. /de/. */
				? sprintf( __( 'This language is inactive, so URLs under %s are not recognised.', 'perflocale' ), $prefix )
				: __( 'This language is inactive, so its URLs are not recognised.', 'perflocale' );
		} elseif ( $permanent ) {
			$lead = $is_path_mode
				/* translators: %s: URL path prefix, e.g. /de/. */
				? sprintf( __( 'Addresses under %s stop working.', 'perflocale' ), $prefix )
				: __( 'Existing URLs for this language will no longer be recognised.', 'perflocale' );
		} else {
			$lead = $is_path_mode
				/* translators: %s: URL path prefix, e.g. /de/. */
				? sprintf( __( 'If you turn this language off, its addresses under %s stop working.', 'perflocale' ), $prefix )
				: __( 'If you deactivate this language, its URLs will no longer be recognised.', 'perflocale' );
		}

		$tail = $is_path_mode
			? __( 'WordPress may then send visitors to an unrelated page, so add redirects for the addresses you still need.', 'perflocale' )
			: __( 'Those URLs still answer, but in the site default language rather than this one.', 'perflocale' );

		return $lead . ' ' . $tail;
	}

	/**
	 * Get language being edited.
	 *
	 * @return object|null
	 */
	public function get_edit_language(): ?object {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$language_id = isset( $_GET['language_id'] ) ? absint( $_GET['language_id'] ) : 0;

		return $language_id > 0 ? $this->repo->find( $language_id ) : null;
	}

	/**
	 * The installable language packs of this page's active languages, by locale.
	 *
	 * Read like Site Health's test: a missing WordPress pack and the packs core's update checks
	 * offered; packs WordPress.org does not offer stay on Site Health only.
	 *
	 * @param array<int, object> $languages Language rows of this page.
	 * @return array
	 * @phpstan-return Packs
	 */
	public function language_packs( array $languages ): array {
		$packs = [
			'locales' => [],
		];

		if ( ! current_user_can( 'perflocale_manage_languages' ) ) {
			return $packs;
		}

		$locales = [];

		foreach ( $languages as $language ) {
			if ( ! empty( $language->is_active ) && isset( $language->locale ) && is_string( $language->locale ) ) {
				$locales[] = $language->locale;
			}
		}

		if ( [] === $locales ) {
			return $packs;
		}

		$report = LanguagePacks::report( $locales, false );

		foreach ( $report['locales'] as $locale => $row ) {
			$findings = LanguagePacks::findings( $row );

			if ( LanguagePacks::MISSING === $findings['core'] || LanguagePacks::OFFERED === $findings['core'] || [] !== $findings['offered'] ) {
				$packs['locales'][ (string) $locale ] = [
					'core'    => $findings['core'],
					'offered' => $findings['offered'],
				];
			}
		}

		return $packs;
	}

	/**
	 * The kinds of packs in a list, short: "WordPress, 1 theme, 2 plugins".
	 *
	 * @param bool  $core  Whether WordPress itself is in the list.
	 * @param array $items Theme and plugin packs.
	 * @return string Escaped text, empty for an empty list.
	 * @phpstan-param list<Item> $items
	 */
	public function pack_kinds( bool $core, array $items ): string {
		$themes  = 0;
		$plugins = 0;

		foreach ( $items as $item ) {
			if ( 'theme' === $item['type'] ) {
				++$themes;
			} else {
				++$plugins;
			}
		}

		$kinds = $core ? [ esc_html__( 'WordPress', 'perflocale' ) ] : [];

		if ( $themes > 0 ) {
			/* translators: %s: number of themes */
			$kinds[] = esc_html( sprintf( _n( '%s theme', '%s themes', $themes, 'perflocale' ), number_format_i18n( $themes ) ) );
		}

		if ( $plugins > 0 ) {
			/* translators: %s: number of plugins */
			$kinds[] = esc_html( sprintf( _n( '%s plugin', '%s plugins', $plugins, 'perflocale' ), number_format_i18n( $plugins ) ) );
		}

		return implode( ', ', $kinds );
	}

	/**
	 * Get per-page from Screen Options.
	 *
	 * @return int
	 */
	public function get_per_page(): int {
		$user   = get_current_user_id();
		$screen = get_current_screen();
		$option = $screen ? $screen->get_option( 'per_page', 'option' ) : '';
		$val    = $option ? (int) get_user_meta( $user, $option, true ) : 0;

		// Clamped on read too: a stored value may exceed the save-time ceiling. The stored
		// preference is not rewritten.
		return \PerfLocale\Helper::normalize_per_page( (int) $val, 20, (string) $option );
	}

	/**
	 * The add/edit form's values: the stored row, or a refused submit's typed fields (LanguageFormKeep), never the URL.
	 *
	 * @param object|null $language Language row, or null on add.
	 * @return array{slug: string, locale: string, name: string, native_name: string, flag: string, text_direction: string, date_format: string, time_format: string, is_active: bool, is_default: bool, make_default: bool, kept_renames: array<int, string>}
	 */
	public static function form_values( ?object $language ): array {
		$is_edit        = $language !== null;
		$slug           = $is_edit ? (string) $language->slug : '';
		$locale         = $is_edit ? (string) $language->locale : '';
		$name           = $is_edit ? $language->name : '';
		$native_name    = $is_edit ? $language->native_name : '';
		$flag           = $is_edit ? (string) $language->flag : '';
		$text_direction = $is_edit ? (string) $language->text_direction : 'ltr';
		$date_format    = $is_edit ? (string) ( $language->date_format ?? '' ) : '';
		$time_format    = $is_edit ? (string) ( $language->time_format ?? '' ) : '';
		$is_active      = $is_edit ? (bool) $language->is_active : true;
		$is_default     = $is_edit && ! empty( $language->is_default );
		$make_default   = $is_default;
		$kept_renames   = [];

		// A refused submit's typed fields (LanguageFormKeep): nothing typed is lost, nothing comes from the URL.
		$kept = \PerfLocale\Admin\LanguageFormKeep::take( $is_edit ? 'edit' : 'add', $is_edit ? \PerfLocale\Util\Scalar::int( \PerfLocale\Util\Scalar::prop( $language, 'id' ) ) : 0 );

		if ( null !== $kept ) {
			$slug           = $kept['slug'];
			$locale         = $kept['locale'];
			$name           = $kept['name'];
			$native_name    = $kept['native_name'];
			$flag           = $kept['flag'];
			$text_direction = in_array( $kept['text_direction'], [ 'ltr', 'rtl' ], true ) ? $kept['text_direction'] : $text_direction;
			$date_format    = $kept['date_format'];
			$time_format    = $kept['time_format'];
			$ticked         = '' !== $kept['is_active'];
			$is_active      = ! $is_edit || $ticked !== ( '1' === $kept['was_active'] ) ? $ticked : $is_active;
			$make_default   = '' !== $kept['is_default'] || $is_default;
			$kept_renames   = explode( ',', $kept['perflocale_rename'] );
		}

		return [
			'slug'           => $slug,
			'locale'         => $locale,
			'name'           => \PerfLocale\Util\Scalar::str( $name ),
			'native_name'    => \PerfLocale\Util\Scalar::str( $native_name ),
			'flag'           => $flag,
			'text_direction' => $text_direction,
			'date_format'    => $date_format,
			'time_format'    => $time_format,
			'is_active'      => $is_active,
			'is_default'     => $is_default,
			'make_default'   => $make_default,
			'kept_renames'   => $kept_renames,
		];
	}

	/**
	 * The predefined languages of the add form's quick select.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function predefined(): array {
		$predefined = require PERFLOCALE_DIR . 'data/languages.php';

		/**
		 * Filters the predefined languages of the "Add Language" quick-select.
		 *
		 * Entry keys (strings): slug (max 10, unique), locale (max 20, unique), name, native_name,
		 * flag (ISO 3166-1 alpha-2), text_direction ('ltr' or 'rtl'), date_format, time_format.
		 *
		 * @hook perflocale/predefined_languages
		 *
		 * @param array<int, array<string, string>> $predefined Bundled languages from `data/languages.php`.
		 */
		return (array) apply_filters( 'perflocale/predefined_languages', $predefined );
	}

	/**
	 * The add form's quick select (combobox, and a select without JS) of the predefined languages.
	 *
	 * @param array<int, array<string, string>> $predefined Predefined languages; none prints nothing.
	 * @return void
	 */
	public function render_quick_select( array $predefined ): void {
		if ( empty( $predefined ) ) {
			return;
		}
		?>
					<?php
					// Popular languages first in their declared order, then the rest by English name;
					// the combobox draws its group divider from `data-popular="1"`.
					$popular_slugs = [
						'en',
						'en-gb',
						'fr',
						'de',
						'es',
						'it',
						'pt-br',
						'pt',
						'zh-cn',
						'zh-tw',
						'ja',
						'ko',
						'ar',
						'ru',
						'hi',
						'nl',
						'pl',
						'tr',
						'sv',
					];
					$popular_order = array_flip( $popular_slugs );

					$popular = [];
					$rest    = [];

					foreach ( $predefined as $pl ) {
						$pl_slug = (string) ( $pl['slug'] ?? '' );
						if ( isset( $popular_order[ $pl_slug ] ) ) {
							$popular[ $popular_order[ $pl_slug ] ] = $pl;
						} else {
							$rest[] = $pl;
						}
					}

					ksort( $popular );
					$popular = array_values( $popular );

					usort( $rest, static fn( $a, $b ) => strcasecmp( (string) ( $a['name'] ?? '' ), (string) ( $b['name'] ?? '' ) ) );

					$render_option = static function ( array $pl, bool $is_popular, int $index ): string {
						$flag       = (string) ( $pl['flag'] ?? '' );
						$flag_emoji = '';

						if ( $flag !== '' && strlen( $flag ) === 2 && Helper::is_ascii_alpha( $flag ) ) {
							// Regional indicators from raw UTF-8 bytes ('A' is U+1F1E6): mb_chr() has no
							// core polyfill and fatals on a host without mbstring.
							$flag_emoji = "\xF0\x9F\x87" . chr( 0xA6 + ord( strtoupper( $flag[0] ) ) - 0x41 )
								. "\xF0\x9F\x87" . chr( 0xA6 + ord( strtoupper( $flag[1] ) ) - 0x41 );
						}

						return sprintf(
							'<li class="perflocale-combo__option" role="option" aria-selected="false"' .
							' id="perflocale-combo-opt-%d"' .
							' data-slug="%s" data-locale="%s" data-name="%s" data-native="%s"' .
							' data-flag="%s" data-dir="%s" data-date-format="%s" data-time-format="%s"%s>' .
							'<span class="perflocale-combo__flag" aria-hidden="true">%s</span>' .
							'<span class="perflocale-combo__label"><strong>%s</strong> <span class="perflocale-combo__native">%s</span></span>' .
							'<span class="perflocale-combo__locale">%s</span>' .
							'</li>',
							$index,
							esc_attr( \PerfLocale\Database\Repository\LanguageSlugInput::for_preset( $pl ) ),
							esc_attr( (string) $pl['locale'] ),
							esc_attr( (string) $pl['name'] ),
							esc_attr( (string) $pl['native_name'] ),
							esc_attr( $flag ),
							esc_attr( (string) $pl['text_direction'] ),
							esc_attr( (string) ( $pl['date_format'] ?? '' ) ),
							esc_attr( (string) ( $pl['time_format'] ?? '' ) ),
							$is_popular ? ' data-popular="1"' : '',
							$flag_emoji !== '' ? esc_html( $flag_emoji ) : '🌐',
							esc_html( \PerfLocale\Util\Scalar::str( $pl['name'] ?? '' ) ),
							esc_html( \PerfLocale\Util\Scalar::str( $pl['native_name'] ?? '' ) ),
							esc_html( \PerfLocale\Util\Scalar::str( $pl['locale'] ?? '' ) )
						);
					};
	?>
					<div class="perflocale-lang-picker">
						<label for="perflocale-combo-input"><?php echo esc_html__( 'Quick select a language', 'perflocale' ); ?></label>
						<div class="perflocale-combo" data-perflocale-combo>
							<input
								id="perflocale-combo-input"
								type="text"
								class="perflocale-combo__input"
								placeholder="<?php echo esc_attr__( 'Search by name, locale, or country code…', 'perflocale' ); ?>"
								autocomplete="off"
								role="combobox"
								aria-controls="perflocale-combo-list"
								aria-autocomplete="list"
								aria-haspopup="listbox"
								aria-expanded="false">
							<ul
								id="perflocale-combo-list"
								class="perflocale-combo__list"
								role="listbox"
								tabindex="-1"
								hidden>
								<?php $opt_index = 0; ?>
								<?php if ( ! empty( $popular ) ) : ?>
									<li class="perflocale-combo__group-label" role="presentation"><?php echo esc_html__( 'Popular', 'perflocale' ); ?></li>
									<?php foreach ( $popular as $pl ) : ?>
										<?php echo wp_kses_post( $render_option( $pl, true, $opt_index++ ) ); ?>
									<?php endforeach; ?>
								<?php endif; ?>

								<?php if ( ! empty( $rest ) ) : ?>
									<li class="perflocale-combo__group-label" role="presentation"><?php echo esc_html__( 'All languages (alphabetical)', 'perflocale' ); ?></li>
									<?php foreach ( $rest as $pl ) : ?>
										<?php echo wp_kses_post( $render_option( $pl, false, $opt_index++ ) ); ?>
									<?php endforeach; ?>
								<?php endif; ?>
							</ul>
							<div class="perflocale-combo__status" role="status" aria-live="polite"></div>
						</div>

						<noscript>
							<select id="perflocale-preset" class="perflocale-lang-picker__select" style="margin-top:8px;">
								<option value=""><?php echo esc_html__( 'Choose a language...', 'perflocale' ); ?></option>
								<?php foreach ( array_merge( $popular, $rest ) as $pl ) : ?>
									<option
										value="<?php echo esc_attr( \PerfLocale\Database\Repository\LanguageSlugInput::for_preset( $pl ) ); ?>"
										data-locale="<?php echo esc_attr( $pl['locale'] ); ?>"
										data-name="<?php echo esc_attr( $pl['name'] ); ?>"
										data-native="<?php echo esc_attr( $pl['native_name'] ); ?>"
										data-flag="<?php echo esc_attr( $pl['flag'] ); ?>"
										data-dir="<?php echo esc_attr( $pl['text_direction'] ); ?>"
										data-date-format="<?php echo esc_attr( $pl['date_format'] ?? '' ); ?>"
										data-time-format="<?php echo esc_attr( $pl['time_format'] ?? '' ); ?>">
										<?php echo esc_html( $pl['name'] . ' - ' . $pl['native_name'] ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</noscript>
					</div>
				<?php
	}

	/**
	 * A value from the redirect that may be named in a notice: no space, at most 32 characters; '' otherwise.
	 *
	 * A crafted link must not put a sentence into a notice; a slug or locale has no space.
	 *
	 * @param string $value Sanitized query value.
	 * @return string
	 */
	private static function url_value( string $value ): string {
		return 1 === preg_match( '/^[^\s\p{Z}\p{C}]{1,32}$/u', $value ) ? $value : '';
	}

	/**
	 * Render admin notice.
	 *
	 * @param string $message Message key.
	 * @return void
	 */
	public function render_admin_notice( string $message ): void {
		// The user's own notices (UserNotice, flagged redirects only); a flagged slug refusal shows nothing else.
		\PerfLocale\Admin\UserNotice::render();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only the flag's presence is read.
		if ( $message === '' || ( isset( $_GET[ \PerfLocale\Admin\UserNotice::FLAG ] ) && in_array( $message, [ 'duplicate_slug', 'invalid_slug', 'slug_refused' ], true ) ) ) {
			return;
		}

		// Duplicate slug or locale, caught by AdminController before the insert.
		if ( $message === 'duplicate_slug' || $message === 'duplicate_locale' ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$dup = isset( $_GET['dup'] ) && is_string( $_GET['dup'] ) ? self::url_value( sanitize_text_field( wp_unslash( $_GET['dup'] ) ) ) : '';

			if ( '' === $dup ) {
				return;
			}

			// A slug is named only when a language has it, with that language (the form's own refusals use UserNotice).
			if ( $message === 'duplicate_slug' ) {
				$repo = \PerfLocale\Plugin::get_instance()->get( 'lang_repo' );
				$lang = $repo instanceof \PerfLocale\Database\Repository\LanguageRepository ? $repo->find_by_slug( $dup ) : null;

				if ( is_object( $lang ) ) {
					echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( \PerfLocale\Database\Repository\LanguageSlugInput::duplicate_text( $dup, \PerfLocale\Admin\LanguageLabel::get( $lang ) ) ) . '</p></div>';
				}

				return;
			}

			echo '<div class="notice notice-error is-dismissible"><p>' . wp_kses(
				sprintf(
					/* translators: %s: locale that already exists */
					__( 'A language with the locale %s already exists. Pick a different locale - each language must have a unique WordPress locale.', 'perflocale' ),
					'<code>' . esc_html( $dup ) . '</code>'
				),
				[ 'code' => [] ]
			) . '</p></div>';
			return;
		}

		// A code whose root path a default-language post holds: nothing was saved.
		if ( $message === 'slug_used_by_content' ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$code = isset( $_GET['dup'] ) && is_string( $_GET['dup'] ) ? sanitize_key( wp_unslash( $_GET['dup'] ) ) : '';
			require_once dirname( __DIR__, 2 ) . '/Translation/LanguageCodeSlugs.php';
			$text = \PerfLocale\Translation\LanguageCodeSlugs::refusal( $code, \PerfLocale\Plugin::get_instance()->settings() );

			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( '' !== $text ? $text : __( 'Nothing was saved: a page used this language code as its address. Try again.', 'perflocale' ) ) . '</p></div>';
			return;
		}

		// A slug change not done (LanguageWrites::refusal()): refused before its row write, or not confirmed after it.
		if ( $message === 'rename_refused' ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$reason = isset( $_GET['reason'] ) && is_string( $_GET['reason'] ) ? sanitize_key( wp_unslash( $_GET['reason'] ) ) : '';
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$slug = isset( $_GET['dup'] ) && is_string( $_GET['dup'] ) ? sanitize_key( wp_unslash( $_GET['dup'] ) ) : '';
			// Named only in the slug shape (a link value): never a sentence.
			$slug = 1 === preg_match( \PerfLocale\Database\Repository\LanguageRepository::SLUG_PATTERN, $slug ) ? $slug : '';
			$text = \PerfLocale\Database\Repository\LanguageWrites::refusal( in_array( $reason, [ 'data', 'data_new', 'content', 'changed', 'unknown', 'failed', 'default_inactive' ], true ) ? $reason : 'busy', $slug );

			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
			return;
		}

		// A name, native name or flag longer than its column: nothing was saved.
		if ( $message === 'too_long' ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$field = isset( $_GET['field'] ) && is_string( $_GET['field'] ) ? sanitize_key( wp_unslash( $_GET['field'] ) ) : '';

			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( \PerfLocale\Database\Repository\LanguageWrites::too_long_notice( $field ) ) . '</p></div>';
			return;
		}

		// A locale without the locale shape: nothing was saved.
		if ( $message === 'invalid_locale' ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . wp_kses(
				sprintf(
					/* translators: %1$s, %2$s and %3$s: example locales */
					__( 'The locale is not valid, so nothing was saved. Use a WordPress locale of up to 20 characters, for example %1$s, %2$s or %3$s.', 'perflocale' ),
					'<code>en_US</code>',
					'<code>pt_BR</code>',
					'<code>de_DE_formal</code>'
				),
				[ 'code' => [] ]
			) . '</p></div>';
			return;
		}

		// A slug routing cannot express: update() refused it before writing, so nothing was saved.
		if ( $message === 'invalid_slug' ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$typed = isset( $_GET['dup'] ) && is_string( $_GET['dup'] ) ? sanitize_text_field( wp_unslash( $_GET['dup'] ) ) : '';
			$bad   = self::url_value( $typed );

			if ( '' !== $typed && '' === $bad ) {
				echo '<div class="notice notice-error is-dismissible"><p>' . wp_kses(
					sprintf(
						/* translators: %1$s and %2$s: example slugs */
						__( 'This slug cannot be used in URLs, so nothing was saved. Use two or three lowercase letters, optionally followed by a hyphen and two or three more - for example %1$s or %2$s.', 'perflocale' ),
						'<code>de</code>',
						'<code>pt-br</code>'
					),
					[ 'code' => [] ]
				) . '</p></div>';
				return;
			}

			if ( '' === $bad ) {
				echo '<div class="notice notice-error is-dismissible"><p>' . wp_kses(
					sprintf(
						/* translators: %1$s and %2$s: example slugs */
						__( 'The slug cannot be empty, so nothing was saved. Use two or three lowercase letters, optionally followed by a hyphen and two or three more - for example %1$s or %2$s.', 'perflocale' ),
						'<code>de</code>',
						'<code>pt-br</code>'
					),
					[ 'code' => [] ]
				) . '</p></div>';
				return;
			}

			echo '<div class="notice notice-error is-dismissible"><p>' . wp_kses(
				sprintf(
					/* translators: %1$s: the rejected language slug, %2$s and %3$s: example slugs */
					__( 'The slug %1$s cannot be used in URLs, so nothing was saved. Use two or three lowercase letters, optionally followed by a hyphen and two or three more - for example %2$s or %3$s.', 'perflocale' ),
					'<code>' . esc_html( $bad ) . '</code>',
					'<code>de</code>',
					'<code>pt-br</code>'
				),
				[ 'code' => [] ]
			) . '</p></div>';
			return;
		}

		// A delete refused because the language still has posts
		// (LanguageRepository::delete_blockers()). The preview screen lists them.
		if ( $message === 'delete_blocked' ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only notice linking the read-only preview.
			$language_id = isset( $_GET['language_id'] ) ? absint( $_GET['language_id'] ) : 0;
			$preview_url = $language_id > 0
				? admin_url( 'admin.php?page=perflocale-languages&action=delete&language_id=' . $language_id )
				: '';

			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__(
				'The language was not deleted because it still has content. Move its posts to the Trash first, or deactivate the language instead: an inactive language keeps its translations linked.',
				'perflocale'
			);

			if ( $preview_url !== '' ) {
				echo ' <a href="' . esc_url( $preview_url ) . '">' . esc_html__( 'See what it still has', 'perflocale' ) . '</a>';
			}

			echo '</p></div>';
			return;
		}

		// A delete refused while the language has URL bases data the database cannot remove with it (LanguageWrites::refusal()).
		if ( $message === 'delete_url_bases' ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( \PerfLocale\Database\Repository\LanguageWrites::refusal( 'delete_data' ) ) . '</p></div>';
			return;
		}

		// A delete the database did not confirm: it may have happened.
		if ( $message === 'delete_unknown' ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html( \PerfLocale\Database\Repository\LanguageWrites::refusal( 'delete_unknown' ) ) . '</p></div>';
			return;
		}

		// A delete that did not happen: delete() rolled back, or it was the default language or a
		// removed id. The site is unchanged.
		if ( $message === 'delete_failed' ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__(
				'The language was not deleted and nothing on the site was changed. The default language cannot be removed, and the language may already be gone - reload this list, and check the error log if it is still here.',
				'perflocale'
			) . '</p></div>';
			return;
		}

		// A refused "Set as Default": LanguageRepository::set_default() rejects a missing or inactive target.
		if ( $message === 'default_change_failed' ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__(
				'The default language was not changed. Only an active language can be the default - activate it first, then set it as default.',
				'perflocale'
			) . '</p></div>';
			return;
		}

		// Turn off / Turn on and the default's refusals name the language from the list's own read.
		if ( in_array( $message, [ 'turned_off', 'turned_on', 'already_default', 'default_refused', 'toggle_failed' ], true ) ) {
			echo self::toggle_notice( $message, $this->notice_language() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in toggle_notice().
			return;
		}

		$text = match ( $message ) {
			// The renames are named in the user's own notices.
			'added', 'added_renamed' => __( 'Language added successfully.', 'perflocale' ),
			'updated' => __( 'Language updated successfully.', 'perflocale' ),
			'deleted' => __( 'Language deleted successfully.', 'perflocale' ),
			'default_changed' => __( 'Default language changed successfully.', 'perflocale' ),
			default => '',
		};

		if ( $text === '' ) {
			return;
		}

		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * The name of the language a notice is about (the redirect's language_id), or '' when it is gone.
	 *
	 * @return string
	 */
	private function notice_language(): string {
		$id   = (int) \PerfLocale\Util\Scalar::query_int( 'language_id' );
		$lang = $id > 0 ? $this->repo->find( $id ) : null;

		return $lang ? \PerfLocale\Admin\LanguageLabel::get( $lang ) : '';
	}

	/**
	 * The notice of a Turn off / Turn on result or a refusal on the default language.
	 *
	 * @param string $message Notice code.
	 * @param string $name    Language name, or ''.
	 * @return string Escaped markup.
	 */
	public static function toggle_notice( string $message, string $name ): string {
		$name = '' !== $name ? $name : __( 'The language', 'perflocale' );

		[ $type, $text ] = match ( $message ) {
			/* translators: %s: language name. */
			'turned_off'      => [ 'success', sprintf( __( '%s is turned off. Its translations are kept, and you can turn it on again at any time.', 'perflocale' ), $name ) ],
			/* translators: %s: language name. */
			'turned_on'       => [ 'success', sprintf( __( '%s is turned on. Its addresses work now.', 'perflocale' ), $name ) ],
			/* translators: %s: language name. */
			'already_default' => [ 'info', sprintf( __( '%s is already the default language, so nothing was changed.', 'perflocale' ), $name ) ],
			'default_refused' => [ 'error', __( 'The default language cannot be turned off or deleted. Set another language as default first.', 'perflocale' ) ],
			default           => [ 'error', __( 'The language was not changed. It may have been deleted, or the database did not answer. Reload this list and try again.', 'perflocale' ) ],
		};

		return '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}
}
