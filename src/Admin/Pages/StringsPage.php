<?php
/**
 * String translations admin page with inline editing and modal editor.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin\Pages;

use PerfLocale\Admin\AdminController;
use PerfLocale\Admin\Typed;
use PerfLocale\Cache\CacheManager;
use PerfLocale\Database\Repository\StringRepository;
use PerfLocale\Database\Repository\TranslationLinkRepository;
use PerfLocale\Helper;
use PerfLocale\Plugin;
use PerfLocale\Util\Scalar;
use PerfLocale\Util\StateHash;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the string translations admin page with inline editing.
 */
final class StringsPage {

	/**
	 * The string row fields this screen reads, with the value shown when a damaged table lacks one.
	 */
	private const ROW_DEFAULTS = [
		'domain'      => '',
		'context'     => '',
		'original'    => '',
		'file_path'   => '',
		'line_number' => 0,
	];

	/**
	 * Nonce action of the save form; a page that sends perflocale_str_shown.
	 *
	 * @var string
	 */
	public const SAVE_NONCE = 'perflocale_string_translations_recorded';

	/**
	 * Inputs the save form posts besides the per-cell ones (twelve with every filter set), plus slack.
	 *
	 * PHP's own cut-off is not exact: see docs-ai/11-code-rationale.md, "StringsPage: save form input budget".
	 *
	 * @var int
	 */
	private const SAVE_FORM_RESERVED_INPUTS = 16;

	/**
	 * The search box's own filters.
	 *
	 * @var array<string, string>
	 */
	private const SEARCH_KEYS = [
		's'           => '',
		'search_mode' => '',
	];

	/**
	 * Plural extra_forms per "string_id_language_id", preloaded by preload_translation_texts().
	 *
	 * @var array<string, array<int, string>>
	 */
	private array $extra_map = [];

	/**
	 * Render the page.
	 *
	 * @return void
	 */
	public function render(): void {
		$plugin       = Plugin::get_instance();
		$cache        = $plugin->get( 'cache' );
		$settings     = $plugin->get( 'settings' );
		$string_repo  = new StringRepository( $cache );
		$lang_repo    = \PerfLocale\Plugin::get_instance()->get( 'lang_repo' );
		$hidden_langs = (array) get_user_meta( get_current_user_id(), 'perflocale_strings_hidden_langs', true );
		$languages    = $lang_repo->get_active();

		// Bulk MT toolbar: MT on, Bulk MT for Strings on, the `perflocale_use_mt` cap and a non-default language.
		$mt_default_lang = $lang_repo->get_default();
		$mt_non_default  = array_values( array_filter( $languages, static fn( $l ) => empty( $l->is_default ) ) );
		$mt_show_toolbar = $settings->mt_enabled()
			&& $settings->mt_bulk_strings_enabled()
			&& current_user_can( 'perflocale_use_mt' )
			&& $mt_default_lang !== null
			&& $mt_non_default !== [];

		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- filter_args() sanitizes each filter.
		$filters     = self::filter_args( wp_unslash( $_GET ) );
		$domain      = $filters['domain_filter'] ?? '';
		$context     = $filters['context_filter'] ?? '';
		$search      = $filters['s'] ?? '';
		$search_mode = $filters['search_mode'] ?? 'contains';
		$status      = $filters['status_filter'] ?? '';
		// Language filter by slug (`?perflocale_lang=de`), as on every other list page; resolved to an ID.
		$lang_slug_filter = $filters['perflocale_lang'] ?? '';
		$lang_filter      = 0;

		if ( $lang_slug_filter !== '' ) {
			$resolved    = $lang_repo->find_by_slug( $lang_slug_filter );
			$lang_filter = $resolved ? (int) $resolved->id : 0;
		}
		$page_num = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// Scan results are passed via a transient (not URL params) to keep pagination URLs clean.
		$scan_result = get_transient( 'perflocale_scan_result_' . get_current_user_id() );
		$scan_new    = is_array( $scan_result ) ? absint( $scan_result['scan_new'] ?? 0 ) : -1;
		$scan_total  = is_array( $scan_result ) ? absint( $scan_result['scan_total'] ?? 0 ) : 0;

		if ( $scan_result ) {
			delete_transient( 'perflocale_scan_result_' . get_current_user_id() );
		}
		$saved = isset( $_GET['saved'] ) ? absint( $_GET['saved'] ) : 0;
		// Cells the save handler could not write; without the notice the typed text would vanish silently.
		$save_failed = isset( $_GET['save_failed'] ) ? absint( $_GET['save_failed'] ) : 0;
		// Edited cells not written because they changed after render: "<string_id>_<lang_id>" list and total.
		$save_stale   = isset( $_GET['save_stale'] ) && is_string( $_GET['save_stale'] ) ? sanitize_text_field( wp_unslash( $_GET['save_stale'] ) ) : '';
		$save_stale_n = isset( $_GET['save_stale_n'] ) && is_string( $_GET['save_stale_n'] ) ? absint( $_GET['save_stale_n'] ) : 0;
		// Edited cells not written because kses removed all their text: same list format.
		$save_emptied   = isset( $_GET['save_emptied'] ) && is_string( $_GET['save_emptied'] ) ? sanitize_text_field( wp_unslash( $_GET['save_emptied'] ) ) : '';
		$save_emptied_n = max( 0, Scalar::query_int( 'save_emptied_n' ) ?? 0 );
		// Edited cells not written because the theme's sprintf() would throw on them: list, total and the first reason.
		$save_format     = isset( $_GET['save_format'] ) && is_string( $_GET['save_format'] ) ? sanitize_text_field( wp_unslash( $_GET['save_format'] ) ) : '';
		$save_format_n   = max( 0, Scalar::query_int( 'save_format_n' ) ?? 0 );
		$save_format_why = isset( $_GET['save_format_why'] ) && is_string( $_GET['save_format_why'] ) ? sanitize_key( wp_unslash( $_GET['save_format_why'] ) ) : '';
		// A save refused because its record of what the page showed was missing or unreadable.
		$save_unchecked = ! empty( $_GET['save_unchecked'] );
		// Edited cells the database could not compare byte for byte.
		$save_mismatch = isset( $_GET['save_mismatch'] ) ? absint( $_GET['save_mismatch'] ) : 0;
		// Edited cells not written because their string was deleted since the page was loaded.
		$save_gone = max( 0, Scalar::query_int( 'save_gone' ) ?? 0 );
		// Edited cells not written because their plural forms could not be encoded.
		$save_unencodable = max( 0, Scalar::query_int( 'save_unencodable' ) ?? 0 );
		// Cells the save skipped: their domain is restricted for this user (no ext-filter needed).
		$restricted_saved = max( 0, Scalar::query_int( 'restricted' ) ?? 0 );

		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		// Page size capped to max_input_vars: PHP drops inputs past it and the save would report
		// success without the tail. See docs-ai/11-code-rationale.md, "StringsPage: save form input budget".
		$per_page = $this->cap_per_page_to_input_vars( $this->get_per_page(), $languages );

		// The domains this user may not see (perflocale/strings/domain_capability): the list, the count, both dropdowns.
		$restricted = \PerfLocale\Strings\Domains::restricted_for_current_user();

		$filter_args = [
			'domain'          => $domain,
			'context'         => $context,
			'search'          => $search,
			'search_mode'     => $search_mode,
			'status'          => $status,
			'language_id'     => $lang_filter,
			'exclude_domains' => $restricted,
		];

		$total_items = $string_repo->count( $filter_args );
		$total_pages = max( 1, (int) ceil( $total_items / $per_page ) );
		// As core's list tables: a save can empty the last page of a filtered list.
		$page_num = min( $page_num, $total_pages );

		$strings = $string_repo->find_all(
			array_merge(
				$filter_args,
				[
					'limit'  => $per_page,
					'offset' => ( $page_num - 1 ) * $per_page,
				]
			)
		);

		// SELECT s.* omits a column the table lost: show it blank, never a PHP error.
		$strings = array_map( static fn( object $s ): object => (object) ( get_object_vars( $s ) + self::ROW_DEFAULTS ), $strings );

		$link_repo       = new TranslationLinkRepository( $cache );
		$translation_map = $this->preload_translations( $strings, $languages, $link_repo );
		$text_map        = $this->preload_translation_texts( $strings, $languages );
		$mo_hints        = $this->get_mo_translation_hints( $strings, $languages );
		$domains         = array_values( array_diff( $this->get_available_domains( $cache ), $restricted ) );
		$contexts        = $this->get_available_contexts( $cache, $restricted );
		$map_notices     = $this->map_size_notices( $plugin->cache(), $plugin->lang_repo()->get_active() );
		$base_url        = admin_url( 'admin.php?page=perflocale-strings' );

		// Every link keeps the active filters; add_query_arg() does not encode values.
		$sort_args = [ 'page' => 'perflocale-strings' ] + array_map( 'rawurlencode', $filters );

		// PO export and import are page-level actions in the header; same language list as the MT toolbar.
		$non_default_langs = $mt_non_default;

		// The import form names the binding ceiling: the smaller of PHP's upload limit and po_max_bytes().
		$po_upload_ceiling = AdminController::format_bytes(
			min( AdminController::max_upload_bytes(), AdminController::po_max_bytes() )
		);

		?>
		<div class="wrap perflocale-strings-page">
			<div class="perflocale-page-header" style="display:flex;align-items:center;flex-wrap:wrap;gap:8px;padding-top:12px;">
				<h1 class="wp-heading-inline" style="margin:0;padding:0;line-height:1;"><?php echo esc_html__( 'String Translations', 'perflocale' ); ?></h1>

				<?php if ( ! empty( $non_default_langs ) ) : ?>
					<details class="perflocale-page-action perflocale-popover" data-perflocale-popover>
						<summary class="button perflocale-btn-icon perflocale-btn-icon--md" style="cursor:pointer;list-style:none;">
							<span class="dashicons dashicons-download"></span>
							<?php echo esc_html__( 'Export PO', 'perflocale' ); ?>
						</summary>
						<form method="post" action="<?php echo esc_url( $base_url ); ?>" class="perflocale-popover__panel">
							<?php wp_nonce_field( 'perflocale_strings_po_export' ); ?>
							<input type="hidden" name="perflocale_strings_action" value="po_export">
							<p style="margin:0 0 6px;"><strong><?php echo esc_html__( 'Export translations as PO', 'perflocale' ); ?></strong></p>
							<label style="display:block;margin-bottom:8px;">
								<span style="display:block;font-size:12px;color:#646970;margin-bottom:2px;"><?php echo esc_html__( 'Language', 'perflocale' ); ?></span>
								<select name="lang" required style="width:100%;">
									<?php foreach ( $non_default_langs as $lang ) : ?>
										<option value="<?php echo esc_attr( $lang->slug ); ?>"><?php echo esc_html( \PerfLocale\Admin\LanguageLabel::get( $lang ) . ' (' . Helper::format_locale_as_bcp47( $lang->slug ) . ')' ); ?></option>
									<?php endforeach; ?>
								</select>
							</label>
							<button type="submit" class="button button-primary"><?php echo esc_html__( 'Download .po', 'perflocale' ); ?></button>
						</form>
					</details>

					<details class="perflocale-page-action perflocale-popover" data-perflocale-popover>
						<summary class="button perflocale-btn-icon perflocale-btn-icon--md" style="cursor:pointer;list-style:none;">
							<span class="dashicons dashicons-upload"></span>
							<?php echo esc_html__( 'Import PO', 'perflocale' ); ?>
						</summary>
						<form method="post" action="<?php echo esc_url( $base_url ); ?>" enctype="multipart/form-data" class="perflocale-popover__panel perflocale-popover__panel--wide">
							<?php wp_nonce_field( 'perflocale_strings_po_import' ); ?>
							<input type="hidden" name="perflocale_strings_action" value="po_import">
							<p style="margin:0 0 6px;"><strong><?php echo esc_html__( 'Import PO file', 'perflocale' ); ?></strong></p>
							<label style="display:block;margin-bottom:8px;">
								<span style="display:block;font-size:12px;color:#646970;margin-bottom:2px;"><?php echo esc_html__( 'Language', 'perflocale' ); ?></span>
								<select name="lang" required style="width:100%;">
									<?php foreach ( $non_default_langs as $lang ) : ?>
										<option value="<?php echo esc_attr( $lang->slug ); ?>"><?php echo esc_html( \PerfLocale\Admin\LanguageLabel::get( $lang ) . ' (' . Helper::format_locale_as_bcp47( $lang->slug ) . ')' ); ?></option>
									<?php endforeach; ?>
								</select>
							</label>
							<label class="perflocale-dropzone" data-perflocale-dropzone style="margin-bottom:8px;">
								<input type="file" name="po_file" accept=".po" required class="perflocale-dropzone__input">
								<div class="perflocale-dropzone__hint">
									<span class="dashicons dashicons-cloud-upload" aria-hidden="true"></span>
									<strong><?php echo esc_html__( 'Drop a .po file here', 'perflocale' ); ?></strong>
									<span>
									<?php
										printf(
											/* translators: %s: 'click to browse' rendered as an inline link */
											esc_html__( 'or %s to choose a file', 'perflocale' ),
											'<em>' . esc_html__( 'click to browse', 'perflocale' ) . '</em>'
										);
									?>
									</span>
								</div>
								<small class="perflocale-dropzone__filename" data-perflocale-dropzone-name></small>
							</label>
							<p style="margin:-2px 0 8px;font-size:11px;color:#646970;">
								<?php
								printf(
									/* translators: %s: largest file this site accepts for upload, e.g. "2 MB". */
									esc_html__( 'Maximum file size: %s.', 'perflocale' ),
									esc_html( $po_upload_ceiling )
								);
								?>
							</p>
							<label style="display:block;margin-bottom:10px;">
								<input type="checkbox" name="replace_mode" value="1">
								<?php echo esc_html__( 'Replace existing translations of the plugins and themes in this file', 'perflocale' ); ?>
							</label>
							<button type="submit" class="button button-primary"><?php echo esc_html__( 'Import', 'perflocale' ); ?></button>
						</form>
					</details>
				<?php endif; ?>

			</div>
			<hr class="wp-header-end">

			<?php
			// Outdated strings held for review, and the outcome of a decision (Content ReSync, only while it is on).
			if ( \PerfLocale\Util\ResyncSwitch::on() ) {
				echo wp_kses( \PerfLocale\Admin\StringReview::html(), \PerfLocale\Admin\StringReview::allowed_html() );

				if ( $mt_show_toolbar && current_user_can( 'perflocale_manage_translations' ) ) {
					$this->render_update_panel( $mt_non_default );
				}
			}
			?>

			<?php if ( $scan_new >= 0 ) : ?>
				<div class="notice notice-success is-dismissible">
					<p>
						<?php
						printf(
							/* translators: %1$s: number of new strings, %2$s: total strings */
							esc_html__( 'Scan complete. %1$s new strings added. Total: %2$s strings in database.', 'perflocale' ),
							'<strong>' . esc_html( number_format_i18n( $scan_new ) ) . '</strong>',
							'<strong>' . esc_html( number_format_i18n( $scan_total ) ) . '</strong>'
						);
						?>
					</p>
				</div>
			<?php endif; ?>

			<?php if ( $saved > 0 ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php /* translators: %d: number of saved translations */ printf( esc_html( _n( '%d translation saved.', '%d translations saved.', $saved, 'perflocale' ) ), esc_html( $saved ) ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( $save_stale_n > 0 ) : ?>
				<div class="notice notice-error is-dismissible">
					<p><?php echo esc_html( self::stale_message( $save_stale, $save_stale_n, Typed::arr( $languages ) ) ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( $save_emptied_n > 0 ) : ?>
				<div class="notice notice-error is-dismissible">
					<p><?php echo esc_html( self::emptied_message( $save_emptied, $save_emptied_n, Typed::arr( $languages ) ) ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( $save_format_n > 0 ) : ?>
				<div class="notice notice-error is-dismissible">
					<p><?php echo esc_html( self::format_message( $save_format, $save_format_n, $save_format_why, Typed::arr( $languages ) ) ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( $save_mismatch > 0 ) : ?>
				<div class="notice notice-error is-dismissible">
					<p><?php echo esc_html( self::mismatch_message( $save_mismatch ) ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( $save_unencodable > 0 ) : ?>
				<div class="notice notice-error is-dismissible">
					<p><?php /* translators: %s: number of translations not saved, formatted for the site's locale */ echo esc_html( sprintf( _n( '%s translation was not saved because the site could not read its plural forms. Ask your host to enable mbstring, then enter the translation again.', '%s translations were not saved because the site could not read their plural forms. Ask your host to enable mbstring, then enter the translations again.', $save_unencodable, 'perflocale' ), number_format_i18n( $save_unencodable ) ) ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( $save_gone > 0 ) : ?>
				<div class="notice notice-error is-dismissible">
					<p><?php /* translators: %d: number of translations that were not saved */ printf( esc_html( _n( '%d translation was not saved: its string no longer exists (merged with an identical string, or removed). Search for the text and enter the translation again.', '%d translations were not saved: their strings no longer exist (merged with identical strings, or removed). Search for the texts and enter the translations again.', $save_gone, 'perflocale' ) ), esc_html( (string) $save_gone ) ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( $save_unchecked ) : ?>
				<div class="notice notice-error is-dismissible">
					<p><?php echo esc_html__( 'Translations not saved: the form lacked the data needed to check for changes others made since you opened it (for example a page opened before an update). Reload the page, then edit and save again.', 'perflocale' ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( $restricted_saved > 0 ) : ?>
				<div class="notice notice-warning is-dismissible">
					<p><?php /* translators: %d: number of translations that were not saved */ printf( esc_html( _n( '%d translation was not saved: its text domain is not available to your account.', '%d translations were not saved: their text domain is not available to your account.', $restricted_saved, 'perflocale' ) ), esc_html( (string) $restricted_saved ) ); ?></p>
				</div>
			<?php endif; ?>

			<?php foreach ( $map_notices as $map_notice ) : ?>
				<div class="notice notice-warning perflocale-strings-map-size">
					<p><?php echo esc_html( $map_notice ); ?></p>
				</div>
			<?php endforeach; ?>

			<?php if ( $save_failed > 0 ) : ?>
				<div class="notice notice-error is-dismissible">
					<p><?php /* translators: %d: number of translations that could not be saved */ printf( esc_html( _n( '%d translation could not be saved and was discarded - a database error stopped the write. Copy your text before reloading, then try again.', '%d translations could not be saved and were discarded - a database error stopped the write. Copy your text before reloading, then try again.', $save_failed, 'perflocale' ) ), esc_html( $save_failed ) ); ?></p>
				</div>
			<?php endif; ?>

			<?php
			// PO import result from a per-user transient, so the redirect carries no result query args.
			$po_import_result = get_transient( 'perflocale_po_import_result_' . get_current_user_id() );

			if ( is_array( $po_import_result ) ) {
				delete_transient( 'perflocale_po_import_result_' . get_current_user_id() );
			}

			// Validation errors come as a URL param that JS strips after display; display only, so no nonce.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$po_message = isset( $_GET['po_message'] ) ? sanitize_key( wp_unslash( (string) $_GET['po_message'] ) ) : '';
			?>

			<?php
			if ( is_array( $po_import_result ) ) :
				$inserted       = (int) ( $po_import_result['inserted'] ?? 0 );
				$updated        = (int) ( $po_import_result['updated'] ?? 0 );
				$unchanged      = (int) ( $po_import_result['unchanged'] ?? 0 );
				$no_translation = (int) ( $po_import_result['no_translation'] ?? 0 );
				$fuzzy_skipped  = (int) ( $po_import_result['fuzzy_skipped'] ?? 0 );
				$err            = (int) ( $po_import_result['errors'] ?? 0 );
				$total_entries  = (int) ( $po_import_result['total_entries'] ?? 0 );
				$sanitized      = (int) ( $po_import_result['sanitized'] ?? 0 );
				$not_imported   = (int) ( $po_import_result['sanitized_empty'] ?? 0 );
				$err_messages   = array_filter( (array) ( $po_import_result['error_messages'] ?? [] ), 'is_string' );
				// Headline counts; msgid-only rows get a separate hint.
				$primary_changes = $inserted + $updated;
				?>
				<div class="notice <?php echo $err > 0 ? 'notice-warning' : 'notice-success'; ?> is-dismissible">
					<p><strong>
					<?php
					if ( $primary_changes === 0 && $unchanged > 0 ) {
						printf(
							/* translators: %d: number of entries already up to date */
							esc_html__( 'PO import: nothing changed (%d translations were already up to date).', 'perflocale' ),
							absint( $unchanged )
						);
					} else {
						printf(
							/* translators: 1: inserted count, 2: updated count, 3: unchanged count */
							esc_html__( 'PO import: %1$d added, %2$d updated, %3$d already up to date.', 'perflocale' ),
							absint( $inserted ),
							absint( $updated ),
							absint( $unchanged )
						);
					}
					?>
					</strong></p>
					<?php if ( $no_translation > 0 || $fuzzy_skipped > 0 || $err > 0 || $sanitized > 0 ) : ?>
						<p style="margin:6px 0 0;color:#646970;font-size:13px;">
						<?php
							$bits = [];
						if ( $no_translation > 0 ) {
							$bits[] = sprintf(
								/* translators: %d: number of msgid-only entries */
								esc_html( _n( '%d entry had no translation (msgid only).', '%d entries had no translation (msgid only).', $no_translation, 'perflocale' ) ),
								$no_translation
							);
						}
						if ( $fuzzy_skipped > 0 ) {
							$bits[] = sprintf(
								/* translators: %d: number of fuzzy entries skipped */
								esc_html( _n( '%d fuzzy entry skipped (marked unreliable in the PO file).', '%d fuzzy entries skipped (marked unreliable in the PO file).', $fuzzy_skipped, 'perflocale' ) ),
								$fuzzy_skipped
							);
						}
						// `sanitized` includes the entries that were not imported at
						// all; those get their own sentence.
						if ( $sanitized - $not_imported > 0 ) {
							$bits[] = sprintf(
								/* translators: %d: number of imported PO entries the HTML filter changed */
								esc_html( _n( '%d imported entry was cleaned before it was saved (characters that cannot be stored safely are removed; for accounts without the unfiltered_html capability, disallowed markup such as scripts is removed too, and other markup may be reformatted).', '%d imported entries were cleaned before they were saved (characters that cannot be stored safely are removed; for accounts without the unfiltered_html capability, disallowed markup such as scripts is removed too, and other markup may be reformatted).', $sanitized - $not_imported, 'perflocale' ) ),
								$sanitized - $not_imported
							);
						}
						if ( $not_imported > 0 ) {
							$bits[] = sprintf(
								/* translators: %d: number of PO entries not imported because the HTML filter emptied them */
								esc_html( _n( '%d entry was not imported because nothing was left after removing HTML that is not allowed.', '%d entries were not imported because nothing was left after removing HTML that is not allowed.', $not_imported, 'perflocale' ) ),
								$not_imported
							);
						}
						if ( $err > 0 ) {
							$bits[] = sprintf(
								/* translators: %d: number of errors */
								esc_html( _n( '%d error.', '%d errors.', $err, 'perflocale' ) ),
								$err
							);
						}
							// Each $bits entry was already passed through esc_html() / esc_html(_n())
							// when it was added to the array, so the implode() output is safe.
							echo wp_kses_post( implode( ' ', $bits ) );
						if ( $total_entries > 0 ) {
							echo ' <em style="color:#8c8f94;">(' . sprintf(
								/* translators: %d: total entries in the PO file */
								esc_html( _n( '%d entry in file', '%d entries in file', $total_entries, 'perflocale' ) ),
								absint( $total_entries )
							) . ')</em>';
						}
						?>
						</p>
					<?php endif; ?>
					<?php foreach ( [ 'note', 'kept_forms' ] as $po_line ) : ?>
						<?php if ( is_string( $po_import_result[ $po_line ] ?? null ) && '' !== $po_import_result[ $po_line ] ) : ?>
							<p><?php echo esc_html( $po_import_result[ $po_line ] ); ?></p>
						<?php endif; ?>
					<?php endforeach; ?>
					<?php if ( $err_messages !== [] ) : ?>
						<ul class="ul-disc">
							<?php foreach ( $err_messages as $err_message ) : ?>
								<li><?php echo esc_html( $err_message ); ?></li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
				</div>
			<?php elseif ( $po_message === 'no_lang' || $po_message === 'missing_input' ) : ?>
				<div class="notice notice-error is-dismissible">
					<p><?php echo esc_html__( 'PO import requires a language and a file.', 'perflocale' ); ?></p>
				</div>
			<?php elseif ( $po_message === 'export_fail' ) : ?>
				<div class="notice notice-error is-dismissible">
					<p><?php echo esc_html__( 'PO export failed: the language could not be found, its translations could not be read, or the export file could not be written. Try again.', 'perflocale' ); ?></p>
				</div>
			<?php elseif ( $po_message === 'too_large' ) : ?>
				<div class="notice notice-error is-dismissible">
					<p>
					<?php
					// The importer's own ceiling: a file over PHP's limit never reaches this gate.
					printf(
						/* translators: %s: largest PO file the importer will parse, e.g. "50 MB". */
						esc_html__( 'The uploaded PO file is larger than the importer accepts (limit: %s). Split it into smaller files, or raise the ceiling with the perflocale/po/max_bytes filter.', 'perflocale' ),
						esc_html( AdminController::format_bytes( AdminController::po_max_bytes() ) )
					);
					?>
					</p>
				</div>
			<?php elseif ( $po_message === 'upload_error' ) : ?>
				<div class="notice notice-error is-dismissible">
					<p>
					<?php
					// PHP refused the upload; only the numeric UPLOAD_ERR_* code travels in the URL.
					// phpcs:ignore WordPress.Security.NonceVerification.Recommended
					$po_upload_err = isset( $_GET['po_upload_err'] ) ? absint( wp_unslash( $_GET['po_upload_err'] ) ) : UPLOAD_ERR_NO_FILE;
					echo esc_html( AdminController::upload_error_message( $po_upload_err ) );
					?>
					</p>
				</div>
			<?php elseif ( $po_message === 'invalid_upload' ) : ?>
				<div class="notice notice-error is-dismissible">
					<p><?php echo esc_html__( 'The uploaded file could not be read. Please try again.', 'perflocale' ); ?></p>
				</div>
			<?php elseif ( $po_message === 'stage_fail' ) : ?>
				<div class="notice notice-error is-dismissible">
					<p><?php echo esc_html__( 'Could not stage uploaded file.', 'perflocale' ); ?></p>
				</div>
			<?php elseif ( $po_message === 'replace_gone' ) : ?>
				<div class="notice notice-error is-dismissible">
					<p><?php echo esc_html__( 'This import was already started or canceled, or it has expired. Choose the file and import it again.', 'perflocale' ); ?></p>
				</div>
			<?php elseif ( $po_message === 'replace_canceled' ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php echo esc_html__( 'The import was canceled and its file deleted.', 'perflocale' ); ?></p>
				</div>
			<?php endif; ?>

			<?php
			// After a PO notice, strings-validate.js (Assets enqueues it for
			// this screen) drops the notice's query arguments from the address
			// bar; this data is its signal.
			if ( $po_message !== '' ) {
				wp_localize_script( 'perflocale-strings-validate', 'perflocaleStrPo', [ 'cleanup' => '1' ] );
			}
			?>

			<?php \PerfLocale\Admin\PluginNav::render(); ?>

			<!-- Toolbar -->
			<div class="perflocale-str-toolbar">
				<div class="perflocale-str-toolbar__left">
					<form method="get" class="perflocale-str-search">
						<input type="hidden" name="page" value="perflocale-strings">
						<?php self::filter_inputs( array_diff_key( $filters, self::SEARCH_KEYS ) ); ?>
						<select name="search_mode" style="min-width:120px;" aria-label="<?php echo esc_attr__( 'Search mode', 'perflocale' ); ?>">
							<option value="contains" <?php selected( $search_mode, 'contains' ); ?>><?php echo esc_html__( 'Contains', 'perflocale' ); ?></option>
							<option value="not_contains" <?php selected( $search_mode, 'not_contains' ); ?>><?php echo esc_html__( 'Does not contain', 'perflocale' ); ?></option>
							<option value="exact" <?php selected( $search_mode, 'exact' ); ?>><?php echo esc_html__( 'Exact match', 'perflocale' ); ?></option>
							<option value="starts_with" <?php selected( $search_mode, 'starts_with' ); ?>><?php echo esc_html__( 'Starts with', 'perflocale' ); ?></option>
							<option value="not_starts_with" <?php selected( $search_mode, 'not_starts_with' ); ?>><?php echo esc_html__( 'Does not start with', 'perflocale' ); ?></option>
							<option value="ends_with" <?php selected( $search_mode, 'ends_with' ); ?>><?php echo esc_html__( 'Ends with', 'perflocale' ); ?></option>
							<option value="not_ends_with" <?php selected( $search_mode, 'not_ends_with' ); ?>><?php echo esc_html__( 'Does not end with', 'perflocale' ); ?></option>
						</select>
						<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php echo esc_attr__( 'Search strings...', 'perflocale' ); ?>" class="perflocale-str-search__input">
						<button type="submit" class="button"><?php echo esc_html__( 'Search', 'perflocale' ); ?></button>
						<?php if ( $search !== '' ) : ?>
							<a href="
							<?php
							echo esc_url(
								add_query_arg(
									array_diff_key( $sort_args, self::SEARCH_KEYS ),
									admin_url( 'admin.php' )
								)
							);
							?>
										" class="button"><?php echo esc_html__( 'Clear', 'perflocale' ); ?></a>
						<?php endif; ?>
					</form>
				</div>
				<div class="perflocale-str-toolbar__right">
					<span class="perflocale-str-toolbar__count"><?php /* translators: %s: total number of strings */ printf( esc_html__( '%s strings', 'perflocale' ), '<strong>' . esc_html( number_format_i18n( $total_items ) ) . '</strong>' ); ?></span>

					<form method="post" action="<?php echo esc_url( $base_url ); ?>" style="display:inline;">
						<?php wp_nonce_field( 'perflocale_scan_strings' ); ?>
						<input type="hidden" name="perflocale_scan" value="1">
						<button type="submit" class="button button-primary perflocale-btn-icon perflocale-btn-icon--md" data-perflocale-submit-busy="<?php echo esc_attr__( 'Scanning…', 'perflocale' ); ?>">
							<span class="dashicons dashicons-search"></span>
							<?php echo esc_html__( 'Scan for Strings', 'perflocale' ); ?>
						</button>
					</form>
				</div>
			</div>

			<!-- Filters - always visible so users can clear criteria when results are empty -->
			<div class="tablenav top">
				<div class="alignleft actions">
					<form method="get" class="perflocale-str-filter" style="display:flex;align-items:center;margin:0;">
						<input type="hidden" name="page" value="perflocale-strings">
						<?php self::filter_inputs( array_intersect_key( $filters, self::SEARCH_KEYS ) ); ?>

						<select name="domain_filter" aria-label="<?php echo esc_attr__( 'Filter by domain', 'perflocale' ); ?>">
							<option value=""><?php echo esc_html__( 'All Domains', 'perflocale' ); ?></option>
							<?php foreach ( $domains as $d ) : ?>
								<option value="<?php echo esc_attr( $d ); ?>" <?php selected( $domain, $d ); ?>><?php echo esc_html( \PerfLocale\Strings\Domains::label( $d ) ); ?></option>
							<?php endforeach; ?>
						</select>

						<?php if ( ! empty( $contexts ) ) : ?>
						<select name="context_filter" aria-label="<?php echo esc_attr__( 'Filter by context', 'perflocale' ); ?>">
							<option value=""><?php echo esc_html__( 'All Contexts', 'perflocale' ); ?></option>
							<?php foreach ( $contexts as $c ) : ?>
								<option value="<?php echo esc_attr( $c ); ?>" <?php selected( $context, $c ); ?>><?php echo esc_html( $c ); ?></option>
							<?php endforeach; ?>
						</select>
						<?php endif; ?>

						<select name="status_filter" aria-label="<?php echo esc_attr__( 'Filter by translation status', 'perflocale' ); ?>">
							<option value=""><?php echo esc_html__( 'All Strings', 'perflocale' ); ?></option>
							<option value="translated" <?php selected( $status, 'translated' ); ?>><?php echo esc_html__( 'Translated', 'perflocale' ); ?></option>
							<option value="untranslated" <?php selected( $status, 'untranslated' ); ?>><?php echo esc_html__( 'Untranslated', 'perflocale' ); ?></option>
							<option value="needs_update" <?php selected( $status, 'needs_update' ); ?>><?php echo esc_html__( 'Needs Update', 'perflocale' ); ?></option>
						</select>

						<select name="perflocale_lang" aria-label="<?php echo esc_attr__( 'Filter by language', 'perflocale' ); ?>">
							<option value=""><?php echo esc_html__( 'All Languages', 'perflocale' ); ?></option>
							<?php foreach ( $languages as $lang ) : ?>
								<option value="<?php echo esc_attr( $lang->slug ); ?>" <?php selected( $lang_slug_filter, $lang->slug ); ?>>
									<?php echo esc_html( \PerfLocale\Admin\LanguageLabel::flagged( $lang ) ); ?>
								</option>
							<?php endforeach; ?>
						</select>

						<button type="submit" class="button" style="white-space:nowrap;"><?php echo esc_html__( 'Filter', 'perflocale' ); ?></button>

						<?php if ( $domain !== '' || $context !== '' || $status !== '' || $lang_slug_filter !== '' ) : ?>
							<a href="
							<?php
							echo esc_url(
								add_query_arg(
									array_intersect_key( $sort_args, [ 'page' => '' ] + self::SEARCH_KEYS ),
									admin_url( 'admin.php' )
								)
							);
							?>
										" class="button" style="white-space:nowrap;margin-left:0.5em;"><?php echo esc_html__( 'Reset', 'perflocale' ); ?></a>
						<?php endif; ?>
					</form>
				</div>
				<?php $this->render_tablenav( $page_num, $total_pages, $total_items, $sort_args ); ?>
			</div>

				<?php
				$has_active_filter = ( $domain !== '' || $context !== '' || $search !== '' || $status !== '' || $lang_slug_filter !== '' );
				// "Translate all" confirms against the whole table; without filters that is $total_items.
				$grand_total = $has_active_filter ? $string_repo->count( [ 'exclude_domains' => $restricted ] ) : $total_items;
				?>

				<?php if ( $mt_show_toolbar ) : ?>
				<div class="perflocale-str-mt-toolbar"
					data-perflocale-mt-toolbar
					data-perflocale-total="<?php echo esc_attr( (string) $total_items ); ?>"
					data-perflocale-grand-total="<?php echo esc_attr( (string) $grand_total ); ?>"
					data-perflocale-has-filter="<?php echo $has_active_filter ? '1' : '0'; ?>"
					data-perflocale-filter="
					<?php
					echo esc_attr(
						\PerfLocale\Admin\Assets::attr_json(
							[
								'domain'      => $domain,
								'context'     => $context,
								'search'      => $search,
								'search_mode' => $search_mode,
								'status'      => $status,
								'language_id' => $lang_filter,
							]
						)
					);
					?>
					">
					<div class="perflocale-str-mt-toolbar__inner">
						<div class="perflocale-str-mt-toolbar__group perflocale-str-mt-toolbar__group--targets">
							<span class="perflocale-str-mt-toolbar__label"><?php echo esc_html__( 'Machine translate to:', 'perflocale' ); ?></span>
							<div class="perflocale-str-mt-toolbar__chips" role="group" aria-label="<?php echo esc_attr__( 'Target languages for machine translation', 'perflocale' ); ?>">
								<?php
								foreach ( $mt_non_default as $lang ) :
									$label = \PerfLocale\Admin\LanguageLabel::flagged( $lang );
									?>
									<label class="perflocale-str-mt-toolbar__chip">
										<input type="checkbox"
											class="perflocale-str-mt-toolbar__chip-input"
											data-perflocale-mt-target="<?php echo esc_attr( (string) (int) $lang->id ); ?>"
											value="<?php echo esc_attr( (string) (int) $lang->id ); ?>">
										<span class="perflocale-str-mt-toolbar__chip-label"><?php echo esc_html( $label ); ?></span>
									</label>
								<?php endforeach; ?>
							</div>
						</div>

						<div class="perflocale-str-mt-toolbar__group perflocale-str-mt-toolbar__group--options">
							<label class="perflocale-str-mt-toolbar__overwrite">
								<input type="checkbox" data-perflocale-mt-overwrite value="1">
								<?php echo esc_html__( 'Overwrite existing translations', 'perflocale' ); ?>
							</label>
						</div>
					</div>

					<div class="perflocale-str-mt-toolbar__action-row">
						<p class="perflocale-str-mt-toolbar__status" data-perflocale-mt-status aria-live="polite"></p>
						<div class="perflocale-str-mt-toolbar__group perflocale-str-mt-toolbar__group--actions">
							<button type="button"
								class="button button-primary perflocale-str-mt-toolbar__btn perflocale-str-mt-toolbar__btn--ids"
								data-perflocale-mt-action="ids"
								hidden>
								<?php echo esc_html__( 'Translate selected', 'perflocale' ); ?>
								<span class="perflocale-str-mt-toolbar__count" data-perflocale-mt-count>(0)</span>
							</button>
							<?php if ( $has_active_filter ) : ?>
								<button type="button"
									class="button perflocale-str-mt-toolbar__btn perflocale-str-mt-toolbar__btn--filter"
									data-perflocale-mt-action="filter">
									<?php
									printf(
										/* translators: %s: count of filtered strings */
										esc_html__( 'Translate filtered (%s)', 'perflocale' ),
										'<strong>' . esc_html( number_format_i18n( $total_items ) ) . '</strong>'
									);
									?>
								</button>
							<?php endif; ?>
							<button type="button"
								class="button perflocale-str-mt-toolbar__btn perflocale-str-mt-toolbar__btn--all"
								data-perflocale-mt-action="all">
								<?php echo esc_html__( 'Translate all', 'perflocale' ); ?>
							</button>
						</div>
					</div>
				</div>
				<?php endif; ?>

				<?php $save_form_id = 'perflocale-str-save-form'; ?>
				<form id="<?php echo esc_attr( $save_form_id ); ?>" method="post" action="<?php echo esc_url( $base_url ); ?>">
					<?php wp_nonce_field( self::SAVE_NONCE ); ?>
					<input type="hidden" name="perflocale_save_string_translations" value="1">
					<?php self::filter_inputs( $filters, 'search' ); ?>
					<input type="hidden" name="paged" value="<?php echo esc_attr( (string) $page_num ); ?>">
					<?php $this->render_shown_field( $strings, Typed::arr( $languages ), $text_map ); ?>

					<div class="perflocale-table-responsive">
					<table class="wp-list-table widefat fixed striped perflocale-str-edit-table">
						<caption class="screen-reader-text"><?php echo esc_html__( 'Strings and their translations, one column per language.', 'perflocale' ); ?></caption>
						<?php if ( ! empty( $strings ) ) : ?>
						<thead>
							<tr>
								<?php if ( $mt_show_toolbar ) : ?>
									<td class="manage-column column-cb check-column">
										<label class="screen-reader-text" for="perflocale-str-cb-select-all"><?php echo esc_html__( 'Select All', 'perflocale' ); ?></label>
										<input id="perflocale-str-cb-select-all" type="checkbox" data-perflocale-mt-select-all>
									</td>
								<?php endif; ?>
								<th scope="col" class="manage-column perflocale-str-col-original"><?php echo esc_html__( 'Original Text', 'perflocale' ); ?></th>
								<th scope="col" class="manage-column perflocale-str-col-domain"><?php echo esc_html__( 'Domain', 'perflocale' ); ?></th>
								<?php
								foreach ( $languages as $lang ) :
									$is_hidden  = in_array( $lang->slug, $hidden_langs, true );
									$lang_title = is_object( $lang ) ? \PerfLocale\Admin\LanguageLabel::described( $lang ) : '';
									$lang_html  = is_object( $lang ) ? \PerfLocale\Admin\LanguageLabel::name_html( $lang ) : '';
									?>
									<th scope="col" class="perflocale-str-edit-table__th-lang" data-perflocale-lang-col="<?php echo esc_attr( $lang->slug ); ?>"<?php echo $is_hidden ? ' style="display:none;"' : ''; ?>>
										<span class="perflocale-th-lang">
											<span class="perflocale-th-lang__flag" aria-hidden="true"><?php echo esc_html( Helper::get_flag_emoji( $lang ) ); ?></span>
											<span class="perflocale-th-lang__name" title="<?php echo esc_attr( $lang_title ); ?>"><?php echo $lang_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside. ?></span>
										</span>
									</th>
								<?php endforeach; ?>
							</tr>
						</thead>
						<?php endif; ?>
						<tbody>
							<?php if ( empty( $strings ) ) : ?>
								<tr class="no-items">
									<td class="perflocale-empty-row" colspan="<?php echo absint( 2 + count( $languages ) + ( $mt_show_toolbar ? 1 : 0 ) ); ?>">
										<?php
										echo $search !== '' || $domain !== '' || $context !== '' || $status !== '' || $lang_filter > 0
											? esc_html__( 'No strings match your criteria.', 'perflocale' )
											: esc_html__( 'No strings yet. Click "Scan for Strings".', 'perflocale' );
										?>
									</td>
								</tr>
							<?php endif; ?>
							<?php
							require_once __DIR__ . '/../../Strings/Placeholders.php';

							foreach ( $strings as $string ) :
								// Sprintf tokens; strings-validate.js reads them with the same Placeholders::TOKEN.
								$placeholders     = \PerfLocale\Strings\Placeholders::extract( (string) $string->original );
								$has_placeholders = ! empty( $placeholders );
								$cell_original    = self::truncate( Scalar::str( Scalar::prop( $string, 'original' ) ), 100 );
								?>
								<tr>
									<?php if ( $mt_show_toolbar ) : ?>
										<th scope="row" class="check-column">
											<label class="screen-reader-text" for="perflocale-str-cb-<?php echo absint( $string->id ); ?>">
												<?php
												printf(
													/* translators: %s: original (untranslated) string preview */
													esc_html__( 'Select string: %s', 'perflocale' ),
													esc_html( self::truncate( (string) $string->original, 60 ) )
												);
												?>
											</label>
											<input id="perflocale-str-cb-<?php echo absint( $string->id ); ?>"
												type="checkbox"
												class="perflocale-str-mt-cb"
												data-perflocale-string-id="<?php echo absint( $string->id ); ?>">
										</th>
									<?php endif; ?>
									<td class="column-primary perflocale-str-col-original">
										<?php if ( '' === trim( Scalar::str( Scalar::prop( $string, 'original' ) ) ) ) : ?>
										<span class="perflocale-str-original perflocale-str-original--empty"><?php echo esc_html__( '(empty)', 'perflocale' ); ?></span>
										<?php else : ?>
										<span class="perflocale-str-original<?php echo $has_placeholders ? ' perflocale-str-original--has-ph' : ''; ?>">
											<?php echo esc_html( self::truncate( (string) $string->original, 100 ) ); ?>
										</span>
										<?php endif; ?>
										<?php if ( ! empty( $string->context ) ) : ?>
											<?php
											/**
											 * Friendly label for a string's context.
											 *
											 * A context is a code identifier (`blogname`); a domain can give its contexts a human name.
											 *
											 * @hook perflocale/strings/context_label
											 * @param string $label   Context, unchanged by default.
											 * @param string $domain  The string's text domain.
											 * @param object $string  The string row.
											 */
											$context_label = (string) apply_filters(
												'perflocale/strings/context_label',
												(string) $string->context,
												(string) ( $string->domain ?? '' ),
												$string
											);
											?>
											<span class="perflocale-str-context"><?php echo esc_html( '' !== $context_label ? $context_label : (string) $string->context ); ?></span>
										<?php endif; ?>
										<?php if ( $string->file_path !== '' ) : ?>
										<div class="perflocale-str-meta" title="<?php echo esc_attr( $this->full_path( $string->file_path ) . ':' . $string->line_number ); ?>">
											<?php echo esc_html( $this->truncate_path( $string->file_path ) . ':' . $string->line_number ); ?>
										</div>
										<?php endif; ?>
									</td>
									<td class="perflocale-str-col-domain" data-colname="<?php echo esc_attr__( 'Domain', 'perflocale' ); ?>">
										<?php $string_domain = Scalar::str( Scalar::prop( $string, 'domain' ) ); ?>
										<code class="perflocale-str-domain" title="<?php echo esc_attr( $string_domain ); ?>"><?php echo esc_html( \PerfLocale\Strings\Domains::label( $string_domain ) ); ?></code>
									</td>
									<?php
									foreach ( $languages as $lang ) :
										$text_key     = $string->id . '_' . $lang->id;
										$trans_text   = $text_map[ $text_key ] ?? '';
										$trans_status = $translation_map[ $text_key ] ?? '';
										$has_trans    = $trans_status !== '';
										$needs_update = $trans_status === 'needs_update';
										$field_name   = 'perflocale_str_trans[' . absint( $string->id ) . '][' . absint( $lang->id ) . ']';
										$ph_json      = esc_attr( \PerfLocale\Admin\Assets::attr_json( $placeholders ) );
										$mo_hint      = $mo_hints[ $text_key ] ?? '';
										$ph_text      = $mo_hint !== '' ? $mo_hint : __( 'Translation...', 'perflocale' );
										$col_hidden   = in_array( $lang->slug, $hidden_langs, true );
										$cell_name    = \PerfLocale\Admin\LanguageLabel::get( $lang ) . ': ' . $cell_original;
										?>
										<td class="perflocale-str-edit-table__td-lang" data-colname="<?php echo esc_attr( \PerfLocale\Admin\LanguageLabel::get( $lang ) ); ?>" data-perflocale-lang-col="<?php echo esc_attr( $lang->slug ); ?>"<?php echo $col_hidden ? ' style="display:none;"' : ''; ?>>
											<div class="perflocale-str-input-wrap">
												<?php if ( $needs_update ) : ?>
													<span class="perflocale-str-needs-update" title="<?php echo esc_attr__( 'Source text changed - review this translation', 'perflocale' ); ?>">&#x26A0;</span>
												<?php endif; ?>
												<textarea rows="1"
													name="<?php echo esc_attr( $field_name ); ?>"
													dir="auto"
													aria-label="<?php echo esc_attr( $cell_name ); ?>"
													class="perflocale-str-input<?php echo $has_trans ? ' perflocale-str-input--filled' : ''; ?><?php echo $needs_update ? ' perflocale-str-input--needs-update' : ''; ?><?php echo ( ! $has_trans && $mo_hint !== '' ) ? ' perflocale-str-input--mo-hint' : ''; ?>"
													placeholder="<?php echo esc_attr( $ph_text ); ?>"><?php echo "\n" . esc_attr( $trans_text ); ?></textarea>
												<button type="button"
													class="perflocale-str-expand-btn"
													title="<?php echo esc_attr__( 'Expand editor', 'perflocale' ); ?>"
													data-original="<?php echo esc_attr( $string->original ); ?>"
													data-context="<?php echo esc_attr( $string->context ); ?>"
													data-field="<?php echo esc_attr( $field_name ); ?>"
													data-string-id="<?php echo esc_attr( (string) Scalar::int( Scalar::prop( $string, 'id' ) ) ); ?>"
													data-language-id="<?php echo esc_attr( (string) Scalar::int( Scalar::prop( $lang, 'id' ) ) ); ?>"
													data-placeholders="<?php echo esc_attr( $ph_json ); ?>"
													data-lang="<?php echo esc_attr( \PerfLocale\Admin\LanguageLabel::get( $lang ) ); ?>"
													data-mo-hint="<?php echo esc_attr( $mo_hint ); ?>">
													<span class="dashicons dashicons-editor-expand"></span>
												</button>
											</div>
											<?php
											// Plural forms 2..N for a language with more than two CLDR forms; form 0 is the
											// singular-context sibling row, form 1 the input above.
											$extra_count = self::extra_form_count( $string, $lang );

											if ( $extra_count > 0 ) :
												$existing_extra = $this->extra_map[ $text_key ] ?? [];
												?>
												<div class="perflocale-str-extra-forms">
													<span class="perflocale-str-extra-forms__label"><?php echo esc_html__( 'Plural forms', 'perflocale' ); ?></span>
													<?php
													for ( $form_i = 2; $form_i < $extra_count + 2; $form_i++ ) :
														/* translators: %d: plural form number */
														$form_name = sprintf( __( 'Form %d', 'perflocale' ), $form_i + 1 );
														?>
														<textarea rows="1"
															name="perflocale_str_extra[<?php echo absint( $string->id ); ?>][<?php echo absint( $lang->id ); ?>][]"
															dir="auto"
															class="perflocale-str-input perflocale-str-input--plural-extra"
															aria-label="<?php echo esc_attr( $cell_name . ', ' . $form_name ); ?>"
															placeholder="<?php echo esc_attr( $form_name ); ?>"><?php echo "\n" . esc_attr( $existing_extra[ $form_i - 2 ] ?? '' ); ?></textarea>
													<?php endfor; ?>
												</div>
											<?php endif; ?>
										</td>
									<?php endforeach; ?>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					</div>

				</form>

				<div class="tablenav bottom perflocale-str-save-row">
					<?php if ( ! empty( $strings ) ) : ?>
						<div class="perflocale-str-save-row__save">
							<?php submit_button( __( 'Save Translations', 'perflocale' ), 'primary', 'submit', false, [ 'form' => $save_form_id ] ); ?>
							<span class="description"><?php echo esc_html__( 'Enter saves. Shift+Enter starts a new line.', 'perflocale' ); ?></span>
						</div>
					<?php endif; ?>
					<?php $this->render_tablenav( $page_num, $total_pages, $total_items, $sort_args ); ?>
				</div>
		</div>

		<!-- Modal Editor -->
		<div id="perflocale-str-modal" class="perflocale-str-modal" style="display:none;">
			<div class="perflocale-str-modal__backdrop"></div>
			<div class="perflocale-str-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="perflocale-str-modal-title">
				<div class="perflocale-str-modal__header">
					<h2 id="perflocale-str-modal-title"><?php echo esc_html__( 'Edit Translation', 'perflocale' ); ?></h2>
					<button type="button" class="perflocale-str-modal__close" title="<?php echo esc_attr__( 'Close', 'perflocale' ); ?>">&times;</button>
				</div>
				<div class="perflocale-str-modal__body">
					<div class="perflocale-str-modal__original">
						<label><?php echo esc_html__( 'Original', 'perflocale' ); ?></label>
						<div id="perflocale-str-modal-original" class="perflocale-str-modal__text"></div>
					</div>
					<div id="perflocale-str-modal-context-wrap" class="perflocale-str-modal__context" style="display:none;">
						<label><?php echo esc_html__( 'Context', 'perflocale' ); ?></label>
						<div id="perflocale-str-modal-context"></div>
					</div>
					<div id="perflocale-str-modal-ph-wrap" class="perflocale-str-modal__placeholders" style="display:none;">
						<label>
							<?php echo esc_html__( 'Placeholders', 'perflocale' ); ?>
							<small>(<?php echo esc_html__( 'click to insert · turns green when present', 'perflocale' ); ?>)</small>
						</label>
						<div id="perflocale-str-modal-ph" class="perflocale-str-modal__ph-list" role="list"></div>
						<p id="perflocale-str-modal-ph-status" class="perflocale-str-modal__ph-status" aria-live="polite"></p>
					</div>
					<div class="perflocale-str-modal__translation">
						<label id="perflocale-str-modal-lang-label" for="perflocale-str-modal-textarea"><?php echo esc_html__( 'Translation', 'perflocale' ); ?></label>
						<textarea id="perflocale-str-modal-textarea" rows="5" dir="auto"></textarea>
						<p id="perflocale-str-modal-refusal" class="perflocale-str-modal__ph-status is-dirty" role="alert" hidden></p>
					</div>
				</div>
				<div class="perflocale-str-modal__footer">
					<button type="button" class="button" id="perflocale-str-modal-cancel"><?php echo esc_html__( 'Cancel', 'perflocale' ); ?></button>
					<button type="button" class="button button-primary" id="perflocale-str-modal-apply"><?php echo esc_html__( 'Apply', 'perflocale' ); ?></button>
				</div>
			</div>
		</div>

		<?php
		// The modal and the per-row placeholder check are in
		// strings-validate.js, which Assets enqueues for this screen; their
		// strings travel on that handle, printed with it in the footer.
		require_once __DIR__ . '/../../Strings/Placeholders.php';

		wp_localize_script(
			'perflocale-strings-validate',
			'perflocaleStrI18n',
			[
				// The chips' token; the modal asks the save's own check (placeholder-check) what it would refuse.
				'token'           => \PerfLocale\Strings\Placeholders::TOKEN,
				'checkUrl'        => rest_url( 'perflocale/v1/strings/placeholder-check' ),
				'checkNonce'      => wp_create_nonce( 'wp_rest' ),
				/* translators: %s: why the pages that show the string could not print the translation. */
				'refused'         => __( 'This translation cannot be saved: %s.', 'perflocale' ),
				'allPresent'      => __( 'All placeholders present.', 'perflocale' ),
				/* translators: %s: comma-separated list of placeholder tokens (e.g. "%1$s, %2$d") missing from the translation. */
				'someMissing'     => __( 'Missing: %s', 'perflocale' ),
				/* translators: %s: comma-separated list of placeholder tokens present in the translation but not in the source string. */
				'someExtra'       => __( 'Extra (more than source): %s', 'perflocale' ),
				'applyConfirm'    => __( 'Translation has placeholder issues. Apply anyway?', 'perflocale' ),
				/* translators: %s: comma-separated list of placeholder tokens missing from the input field's value. */
				'inputMissing'    => __( 'Missing placeholder(s): %s', 'perflocale' ),
				'translation'     => __( 'Translation', 'perflocale' ),
				/* translators: %s: language name, label of the Edit Translation field. */
				'langTranslation' => __( '%s Translation', 'perflocale' ),
			]
		);
	}

	/**
	 * "Translate outdated and missing strings": target languages, missing strings (written) and outdated ones (their
	 * new machine translation held for review). Its only button is Estimate; the estimate step offers Start.
	 *
	 * @param array<int|string, mixed> $languages The non-default active languages.
	 * @return void
	 */
	private function render_update_panel( array $languages ): void {
		?>
		<details class="perflocale-strings-update" id="perflocale-strings-update">
			<summary class="button"><?php echo esc_html__( 'Translate outdated and missing strings', 'perflocale' ); ?></summary>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=perflocale-strings' ) ); ?>" class="perflocale-strings-update__form">
				<?php wp_nonce_field( 'perflocale_strings_update' ); ?>
				<input type="hidden" name="perflocale_strings_action" value="update_strings">
				<fieldset class="perflocale-strings-update__group">
					<legend><?php echo esc_html__( 'Target languages', 'perflocale' ); ?></legend>
					<?php
					foreach ( $languages as $lang ) :
						if ( ! is_object( $lang ) ) {
							continue;
						}

						?>
						<label>
							<input type="checkbox" name="strings_lang_ids[]" value="<?php echo esc_attr( (string) Scalar::int( Scalar::prop( $lang, 'id' ) ) ); ?>" checked>
							<?php echo esc_html( \PerfLocale\Admin\LanguageLabel::flagged( $lang ) ); ?>
						</label>
					<?php endforeach; ?>
				</fieldset>
				<fieldset class="perflocale-strings-update__group">
					<legend><?php echo esc_html__( 'Strings', 'perflocale' ); ?></legend>
					<label>
						<input type="checkbox" name="strings_missing" value="1" checked>
						<?php echo esc_html__( 'Missing strings: machine translate them', 'perflocale' ); ?>
					</label>
					<label>
						<input type="checkbox" name="strings_outdated" value="1" checked>
						<?php echo esc_html__( 'Outdated strings: machine translate them again and hold each one for review', 'perflocale' ); ?>
					</label>
				</fieldset>
				<p class="perflocale-strings-update__actions">
					<button type="submit" class="button button-primary"><?php echo esc_html__( 'Estimate', 'perflocale' ); ?></button>
				</p>
				<p class="description"><?php echo esc_html__( 'The estimate shows how many strings and characters would be sent. Nothing is sent until you press Start.', 'perflocale' ); ?></p>
				<input type="hidden" name="perflocale_form_end" value="1">
			</form>
		</details>
		<?php
	}

	/**
	 * The screen's active filters: the one list its links, its forms and the save's redirect carry.
	 *
	 * @since 1.0.8.3
	 *
	 * @param array<mixed> $raw Unslashed query or form input.
	 * @return array<string, string> The set filters by query argument, not encoded.
	 */
	public static function filter_args( array $raw ): array {
		$raw = array_filter( $raw, 'is_string' );
		$out = [
			'domain_filter'   => sanitize_text_field( $raw['domain_filter'] ?? '' ),
			// A stored context is kept as given: matched exactly (prepared), escaped where shown.
			'context_filter'  => $raw['context_filter'] ?? '',
			's'               => sanitize_text_field( $raw['s'] ?? '' ),
			'search_mode'     => sanitize_key( $raw['search_mode'] ?? '' ),
			'status_filter'   => sanitize_key( $raw['status_filter'] ?? '' ),
			'perflocale_lang' => sanitize_key( $raw['perflocale_lang'] ?? '' ),
		];

		// 'contains' is the default: not listed.
		if ( ! in_array( $out['search_mode'], [ 'not_contains', 'exact', 'starts_with', 'not_starts_with', 'ends_with', 'not_ends_with' ], true ) ) {
			$out['search_mode'] = '';
		}

		return array_filter( $out, static fn( string $value ): bool => '' !== $value );
	}

	/**
	 * Print filters as a form's hidden inputs.
	 *
	 * @param array<string, string> $filters     From filter_args().
	 * @param string                $search_name Input name of the search text.
	 * @return void
	 */
	private static function filter_inputs( array $filters, string $search_name = 's' ): void {
		foreach ( $filters as $name => $value ) {
			printf( '<input type="hidden" name="%s" value="%s">', esc_attr( 's' === $name ? $search_name : $name ), esc_attr( $value ) );
		}
	}

	/**
	 * Render standard WP tablenav pagination.
	 *
	 * @param int                  $current Current page.
	 * @param int                  $total_pages Total pages.
	 * @param int                  $total_items Total items.
	 * @param array<string,string> $base_args URL args.
	 * @return void
	 */
	private function render_tablenav( int $current, int $total_pages, int $total_items, array $base_args ): void {
		// Ensure transient scan params never leak into pagination links.
		unset( $base_args['scan_new'], $base_args['scan_total'], $base_args['saved'], $base_args['save_failed'], $base_args['save_stale'], $base_args['save_stale_n'], $base_args['save_emptied'], $base_args['save_emptied_n'], $base_args['save_format'], $base_args['save_format_n'], $base_args['save_format_why'], $base_args['save_unchecked'], $base_args['save_mismatch'], $base_args['save_gone'], $base_args['save_unencodable'], $base_args['restricted'] );

		$page_links = paginate_links(
			[
				'base'      => add_query_arg( array_merge( $base_args, [ 'paged' => '%#%' ] ), admin_url( 'admin.php' ) ),
				'format'    => '',
				'prev_text' => '&laquo;',
				'next_text' => '&raquo;',
				'total'     => $total_pages,
				'current'   => $current,
			]
		);

		echo '<div class="tablenav-pages">';

		if ( $page_links ) {
			echo wp_kses_post( '<span class="pagination-links">' . $page_links . '</span>' );
		}

		echo '</div>';
	}

	/**
	 * Get per-page from Screen Options.
	 *
	 * @return int
	 */
	private function get_per_page(): int {
		$user   = get_current_user_id();
		$screen = get_current_screen();
		$option = $screen ? $screen->get_option( 'per_page', 'option' ) : '';
		$val    = $option ? (int) get_user_meta( $user, $option, true ) : 0;

		// Clamped on read too: a stored value may exceed the save-time ceiling. The stored
		// preference is not rewritten.
		return \PerfLocale\Helper::normalize_per_page( (int) $val, 20, (string) $option );
	}

	/**
	 * A row's field as a string; '' when missing or not scalar.
	 *
	 * @param mixed  $row  Row object.
	 * @param string $name Field.
	 * @return string
	 */
	private static function field( $row, string $name ): string {
		return is_object( $row ) ? Typed::str( get_object_vars( $row )[ $name ] ?? '' ) : '';
	}

	/**
	 * Plural forms 2..N the grid shows for a cell: plural rows of a language with more than two CLDR forms.
	 *
	 * @param mixed $row  Strings row.
	 * @param mixed $lang Language; carries `locale`.
	 * @return int
	 */
	public static function extra_form_count( $row, $lang ): int {
		$context = self::field( $row, 'context' );

		if ( 'plural' !== $context && ! str_ends_with( $context, ' (plural)' ) ) {
			return 0;
		}

		return max( 0, \PerfLocale\Strings\PluralRules::nplurals( self::field( $lang, 'locale' ) ) - 2 );
	}

	/**
	 * A grid field's text with "\n" line ends. In a blank text the breaks go, so breaks alone are an empty field; spaces stay.
	 *
	 * @param string $text Stored or posted text.
	 * @return string
	 */
	public static function line_ends( string $text ): string {
		return '' === trim( $text ) ? str_replace( [ "\r", "\n" ], '', $text ) : str_replace( [ "\r\n", "\r" ], "\n", $text );
	}

	/**
	 * Fingerprint of a grid cell (form 1, then the plural forms shown) as the browser posts it back.
	 *
	 * Stored text goes through the field's esc_attr() and the browser's decoding; a browser posts every line end as CRLF.
	 *
	 * @param string        $text   Form 1.
	 * @param array<string> $extras Forms 2..N.
	 * @param bool          $stored True for stored text, false for posted text.
	 * @return string
	 */
	public static function cell_fingerprint( string $text, array $extras, bool $stored ): string {
		$forms = [];

		foreach ( array_merge( [ $text ], array_values( $extras ) ) as $form ) {
			$form    = $stored ? html_entity_decode( esc_attr( (string) $form ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : (string) $form;
			$forms[] = self::line_ends( $form );
		}

		// Blank trailing plural fields equal no stored forms.
		for ( $last = count( $forms ) - 1; $last > 0 && '' === $forms[ $last ]; --$last ) {
			unset( $forms[ $last ] );
		}

		return md5( implode( "\x1e", $forms ) );
	}

	/**
	 * The save form's record of what each cell showed: one hidden input (one input var for any grid size), JSON
	 * "<string_id>_<lang_id>" => cell_fingerprint(), cells that showed blank left out.
	 *
	 * @param array<mixed>         $strings   Strings on this page.
	 * @param array<mixed>         $languages Languages.
	 * @param array<string,string> $text_map  Form 1 per "<string_id>_<lang_id>".
	 * @return void
	 */
	private function render_shown_field( array $strings, array $languages, array $text_map ): void {
		$blank = self::cell_fingerprint( '', [], true );
		$shown = [];

		foreach ( $strings as $string ) {
			foreach ( $languages as $lang ) {
				$key    = (int) self::field( $string, 'id' ) . '_' . (int) self::field( $lang, 'id' );
				$extras = array_slice( $this->extra_map[ $key ] ?? [], 0, self::extra_form_count( $string, $lang ) );
				$print  = self::cell_fingerprint( $text_map[ $key ] ?? '', $extras, true );

				if ( $print !== $blank ) {
					$shown[ $key ] = $print;
				}
			}
		}

		echo '<input type="hidden" name="perflocale_str_shown" value="' . esc_attr( \PerfLocale\Admin\Assets::attr_json( (object) $shown ) ) . '">';
	}

	/**
	 * Notice for cells the database could not compare bytewise (table and connection character sets differ).
	 *
	 * @param int $count Cells not written.
	 * @return string
	 */
	private static function mismatch_message( int $count ): string {
		return sprintf(
			/* translators: %s: number of translations not saved, formatted for the site's locale */
			_n(
				'%s translation was not saved: the database stores the text in another character set than it compares it in, so the save could not check whether someone else changed it. Ask your host to convert the PerfLocale tables to utf8mb4, then save again.',
				'%s translations were not saved: the database stores the text in another character set than it compares it in, so the save could not check whether someone else changed them. Ask your host to convert the PerfLocale tables to utf8mb4, then save again.',
				$count,
				'perflocale'
			),
			number_format_i18n( $count )
		);
	}

	/**
	 * Notice for edited cells the save did not write because they changed after the page was loaded.
	 *
	 * @param string       $cells     Up to ten "<string_id>_<lang_id>" pairs, comma-separated (from the URL).
	 * @param int          $total     Cells not written.
	 * @param array<mixed> $languages Active languages.
	 * @return string
	 */
	private static function stale_message( string $cells, int $total, array $languages ): string {
		return sprintf(
			/* translators: 1: number of translations not saved, 2: list of strings with their language. */
			_n(
				'%1$d translation was not saved because someone else changed it after you opened this page: %2$s. Your edit was discarded: check the current text, then edit it again.',
				'%1$d translations were not saved because someone else changed them after you opened this page: %2$s. Your edits were discarded: check the current text, then edit them again.',
				$total,
				'perflocale'
			),
			$total,
			wp_sprintf( '%l', self::cell_items( $cells, $total, $languages ) )
		);
	}

	/**
	 * Notice for edited cells the save did not write because the theme's sprintf() would throw on them.
	 *
	 * @param string       $cells     Up to ten "<string_id>_<lang_id>" pairs, comma-separated (from the URL).
	 * @param int          $total     Cells not written.
	 * @param string       $why       The first cell's Placeholders::refusal() reason.
	 * @param array<mixed> $languages Active languages.
	 * @return string
	 */
	private static function format_message( string $cells, int $total, string $why, array $languages ): string {
		require_once __DIR__ . '/../../Strings/Placeholders.php';

		return sprintf(
			/* translators: 1: number of translations not saved, 2: list of strings with their language, 3: why the first one was refused. */
			_n(
				'%1$d translation was not saved because the pages that show it could not print it: %2$s. The first one: %3$s. Correct it in its cell, then press Enter.',
				'%1$d translations were not saved because the pages that show them could not print them: %2$s. The first one: %3$s. Correct them in their cells, then press Enter.',
				$total,
				'perflocale'
			),
			$total,
			wp_sprintf( '%l', self::cell_items( $cells, $total, $languages ) ),
			\PerfLocale\Strings\Placeholders::message( $why )
		);
	}

	/**
	 * Notice for edited cells not saved because kses removed all their text.
	 *
	 * @param string       $cells     Comma-separated "<string_id>_<lang_id>" list (at most 10, from the URL).
	 * @param int          $total     Number of cells not saved.
	 * @param array<mixed> $languages Languages, for their names.
	 * @return string
	 */
	private static function emptied_message( string $cells, int $total, array $languages ): string {
		return sprintf(
			/* translators: 1: number of translations not saved, 2: list of strings with their language. */
			_n(
				'%1$d translation was not saved because only HTML that is not allowed was entered: %2$s. Nothing was changed. Enter the text without that HTML, or empty the field to delete the translation.',
				'%1$d translations were not saved because only HTML that is not allowed was entered: %2$s. Nothing was changed. Enter the text without that HTML, or empty the field to delete a translation.',
				$total,
				'perflocale'
			),
			$total,
			wp_sprintf( '%l', self::cell_items( $cells, $total, $languages ) )
		);
	}

	/**
	 * A notice's cell list: each cell as its shortened original and language name, then "N more".
	 *
	 * @param string       $cells     Comma-separated "<string_id>_<lang_id>" list (at most 10, from the URL).
	 * @param int          $total     Number of cells.
	 * @param array<mixed> $languages Languages, for their names.
	 * @return array<int, string>
	 */
	private static function cell_items( string $cells, int $total, array $languages ): array {
		$names = [];

		foreach ( $languages as $lang ) {
			$names[ (int) self::field( $lang, 'id' ) ] = self::field( $lang, 'name' );
		}

		$pairs = [];

		foreach ( array_slice( explode( ',', $cells ), 0, 10 ) as $cell ) {
			if ( 1 === preg_match( '/^(\d+)_(\d+)$/', $cell, $m ) ) {
				$pairs[] = [ (int) $m[1], (int) $m[2] ];
			}
		}

		$originals = self::visible_originals( array_column( $pairs, 0 ) );
		$items     = [];

		foreach ( $pairs as [ $string_id, $lang_id ] ) {
			/* translators: 1: original string (shortened), 2: language name. */
			$items[] = sprintf( __( '"%1$s" (%2$s)', 'perflocale' ), isset( $originals[ $string_id ] ) ? self::truncate( $originals[ $string_id ], 60 ) : '#' . $string_id, $names[ $lang_id ] ?? '#' . $lang_id );
		}

		$more = $total - count( $items );

		if ( $more > 0 && [] !== $items ) {
			/* translators: %d: number of further translations not saved; the last item of a list ("A, B, and 3 more"). */
			$items[] = sprintf( _n( '%d more', '%d more', $more, 'perflocale' ), $more );
		}

		return $items;
	}

	/**
	 * Bounds the grid page size so the save form never posts more inputs than PHP accepts.
	 *
	 * Assumes every row is a plural row: the size is fixed before the rows are queried.
	 *
	 * @param int                $per_page       Rows per page the operator asked for.
	 * @param array<int, object> $languages      Active languages; each carries a `locale`.
	 * @param int|null           $max_input_vars Limit override for tests; null reads the live ini.
	 * @return int Rows per page, never below 1.
	 */
	private function cap_per_page_to_input_vars( int $per_page, array $languages, ?int $max_input_vars = null ): int {
		$limit = $max_input_vars ?? (int) ini_get( 'max_input_vars' );

		// A non-positive reading means an unreadable ini (PHP has no "unlimited" value): keep the
		// operator's page size.
		if ( $limit <= 0 || [] === $languages ) {
			return $per_page;
		}

		$per_row = 0;

		foreach ( $languages as $lang ) {
			$extra    = \PerfLocale\Strings\PluralRules::nplurals( (string) ( $lang->locale ?? '' ) ) - 2;
			$per_row += 1 + max( 0, $extra );
		}

		if ( $per_row < 1 ) {
			return $per_page;
		}

		$budget = max( 0, $limit - self::SAVE_FORM_RESERVED_INPUTS );

		return max( 1, min( $per_page, intdiv( $budget, $per_row ) ) );
	}

	/**
	 * Preloads translation statuses: "<string_id>_<lang_id>" to the link's status, no entry without a link.
	 *
	 * @param array<int,object>         $strings Strings.
	 * @param array<int,object>         $languages Languages.
	 * @param TranslationLinkRepository $link_repo Link repo.
	 * @return array<string,string>
	 */
	private function preload_translations( array $strings, array $languages, TranslationLinkRepository $link_repo ): array {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$map       = [];
		$group_ids = [];

		foreach ( $strings as $s ) {
			if ( ! empty( $s->group_id ) ) {
				$group_ids[] = (int) $s->group_id;
			}
		}

		if ( empty( $group_ids ) || empty( $languages ) ) {
			return $map;
		}

		global $wpdb;

		$links_table  = \PerfLocale\Database\Schema::table( 'translation_links' );
		$placeholders = implode( ',', array_fill( 0, count( $group_ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$links = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT group_id, language_id, status FROM %i WHERE group_id IN ({$placeholders})",
				$links_table,
				...$group_ids
			)
		);

		$glm = [];

		foreach ( $links as $l ) {
			$glm[ (int) $l->group_id ][ (int) $l->language_id ] = $l->status ?? 'translated';
		}

		foreach ( $strings as $s ) {
			if ( empty( $s->group_id ) ) {
				continue;
			}

			foreach ( $languages as $lang ) {
				if ( isset( $glm[ (int) $s->group_id ][ (int) $lang->id ] ) ) {
					$map[ $s->id . '_' . $lang->id ] = $glm[ (int) $s->group_id ][ (int) $lang->id ];
				}
			}
		}

		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return $map;
	}

	/**
	 * Preload translation texts.
	 *
	 * @param array<int,object> $strings Strings.
	 * @param array<int,object> $languages Languages.
	 * @return array<string,string>
	 */
	private function preload_translation_texts( array $strings, array $languages ): array {
		if ( empty( $strings ) || empty( $languages ) ) {
			return [];
		}

		global $wpdb;

		$string_ids   = array_values( array_unique( array_map( static fn( $s ): int => (int) $s->id, $strings ) ) );
		$language_ids = array_values( array_unique( array_map( static fn( $l ): int => (int) $l->id, $languages ) ) );

		$string_ids   = array_filter( $string_ids, static fn( int $id ): bool => $id > 0 );
		$language_ids = array_filter( $language_ids, static fn( int $id ): bool => $id > 0 );

		if ( $string_ids === [] || $language_ids === [] ) {
			return [];
		}

		$st_table = \PerfLocale\Database\Schema::table( 'string_translations' );

		// One query on the (string_id, language_id) primary key.
		$s_placeholders = implode( ',', array_fill( 0, count( $string_ids ), '%d' ) );
		$l_placeholders = implode( ',', array_fill( 0, count( $language_ids ), '%d' ) );

		$args = array_merge( $string_ids, $language_ids );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT string_id, language_id, translation, extra_forms FROM %i WHERE string_id IN ({$s_placeholders}) AND language_id IN ({$l_placeholders})",
				$st_table,
				...$args
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter

		$map             = [];
		$this->extra_map = [];

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$key  = (int) $row->string_id . '_' . (int) $row->language_id;
				$text = (string) $row->translation;

				// Empty rows skipped here, not in SQL: under a PAD SPACE collation "translation != ''" also drops whitespace-only
				// text, which the save's stale check reads byte for byte.
				if ( '' === $text ) {
					continue;
				}

				$map[ $key ] = $text;

				if ( isset( $row->extra_forms ) && $row->extra_forms !== null && $row->extra_forms !== '' ) {
					$decoded = json_decode( (string) $row->extra_forms, true );

					if ( is_array( $decoded ) && $decoded !== [] ) {
						$this->extra_map[ $key ] = array_map( 'strval', $decoded );
					}
				}
			}
		}

		return $map;
	}

	/**

	/**
	 * The originals of the ids the current user may see, read by this SELECT only; a hidden, missing or unread string
	 * has none (the ids come from the URL).
	 *
	 * @param array<int, int> $ids String ids.
	 * @return array<int, string> Id => original.
	 */
	private static function visible_originals( array $ids ): array {
		global $wpdb;

		$ids        = array_values( array_unique( array_filter( $ids, static fn( int $id ): bool => $id > 0 ) ) );
		$restricted = array_values( array_filter( \PerfLocale\Strings\Domains::restricted_for_current_user(), static fn( string $d ): bool => '' !== $d ) );

		if ( [] === $ids || ! $wpdb instanceof \wpdb ) {
			return [];
		}

		$sql  = 'SELECT id, original FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';
		$sql .= [] === $restricted ? '' : ' AND CAST(domain AS BINARY) NOT IN (' . implode( ',', array_fill( 0, count( $restricted ), 'CAST(%s AS BINARY)' ) ) . ')';

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Both lists are placeholders only.
		$prepared = $wpdb->prepare( $sql, array_merge( [ \PerfLocale\Database\Schema::table( 'strings' ) ], $ids, $restricted ) );
		$out      = [];

		foreach ( \PerfLocale\Database\Readback::select( $wpdb, is_string( $prepared ) ? $prepared : null ) ?? [] as $row ) {
			$out[ \PerfLocale\Util\Scalar::int( $row['id'] ?? 0 ) ] = \PerfLocale\Util\Scalar::str( $row['original'] ?? '' );
		}

		return $out;
	}

	/**
	 * Get available domains.
	 *
	 * @param CacheManager $cache Unused; kept for signature parity with the sibling getters.
	 * @return array<int,string>
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Signature parity with sibling page-data getters.
	private function get_available_domains( CacheManager $cache ): array {
		// Cached like get_available_contexts(): generation-folded key, so a strings bump invalidates it.
		$domains_key = \PerfLocale\Cache\CacheManager::l2_key( 'available_domains', 'perflocale_strings' );
		$cached      = wp_cache_get( $domains_key, 'perflocale_strings' );

		// An entry cached before the '' row was left out may hold null for it.
		if ( is_array( $cached ) ) {
			return array_values( array_filter( $cached, static fn( $d ): bool => is_string( $d ) && '' !== $d ) );
		}

		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return [];
		}

		// No '' row: the "All Domains" option already covers it. Only this SELECT's own rows are listed and cached.
		$sql  = $wpdb->prepare( "SELECT DISTINCT domain FROM %i WHERE domain <> '' ORDER BY domain ASC", \PerfLocale\Database\Schema::table( 'strings' ) );
		$rows = \PerfLocale\Database\Readback::select( $wpdb, is_string( $sql ) ? $sql : null );

		if ( null === $rows ) {
			return [];
		}

		$result = array_map( static fn( array $row ): string => \PerfLocale\Util\Scalar::str( $row['domain'] ?? '' ), $rows );

		wp_cache_set( $domains_key, $result, 'perflocale_strings', 5 * MINUTE_IN_SECONDS );

		return $result;
	}

	/**
	 * Get distinct context values from the strings table, without the lookup-only domains (thousands of machine ids)
	 * and the user's restricted ones.
	 *
	 * Generation-folded cache key; the 5-minute TTL covers contexts the scanner adds.
	 *
	 * @param CacheManager       $cache      Unused; kept for signature parity with the sibling getters.
	 * @param array<int, string> $restricted Domains the current user may not see.
	 * @return array<int,string>
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Signature parity with sibling page-data getters.
	private function get_available_contexts( CacheManager $cache, array $restricted = [] ): array {
		$excluded = array_values( array_unique( array_merge( \PerfLocale\Strings\Domains::LOOKUP_ONLY, $restricted ) ) );
		sort( $excluded );

		$contexts_key = \PerfLocale\Cache\CacheManager::l2_key( 'available_contexts_' . StateHash::plain( ...array_map( 'strval', $excluded ) ), 'perflocale_strings' );
		$cached       = wp_cache_get( $contexts_key, 'perflocale_strings' );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return [];
		}

		$table        = \PerfLocale\Database\Schema::table( 'strings' );
		$placeholders = implode( ',', array_fill( 0, count( $excluded ), 'CAST(%s AS BINARY)' ) );

		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The NOT IN list is placeholders only; byte for byte, as Domains::is_restricted().
		$sql = $wpdb->prepare(
			"SELECT DISTINCT context FROM %i WHERE context != '' AND CAST(domain AS BINARY) NOT IN ({$placeholders}) ORDER BY context ASC",
			array_merge( [ $table ], $excluded )
		);

		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		// Only this SELECT's own rows, and only those are cached: a cancelled one leaves another query's rows.
		$rows = \PerfLocale\Database\Readback::select( $wpdb, is_string( $sql ) ? $sql : null );

		if ( null === $rows ) {
			return [];
		}

		$result = array_map( static fn( array $row ): string => \PerfLocale\Util\Scalar::str( $row['context'] ?? '' ), $rows );

		wp_cache_set( $contexts_key, $result, 'perflocale_strings', 5 * MINUTE_IN_SECONDS );

		return $result;
	}

	/**
	 * One notice per active non-default language whose cached string map is over StringTranslation::MAP_NOTICE_BYTES.
	 * Reads the stored row sizes in one query, never a map; under an external object cache the size the build stored
	 * (stored_map_bytes()).
	 *
	 * @param CacheManager       $cache     Cache.
	 * @param array<int, object> $languages Active languages.
	 * @return array<int, string>
	 */
	private function map_size_notices( CacheManager $cache, array $languages ): array {
		$notices = [];
		$keys    = [];

		foreach ( $languages as $language ) {
			if ( Scalar::int( Scalar::prop( $language, 'is_default' ) ) === 0 ) {
				$keys[] = 'all_str3_translations_' . Scalar::int( Scalar::prop( $language, 'id' ) );
			}
		}

		require_once __DIR__ . '/../../Cache/CacheDiagnostics.php';
		$stored = \PerfLocale\Cache\CacheDiagnostics::stored_bytes( $cache, $keys, 'perflocale_strings' );

		foreach ( $languages as $language ) {
			if ( Scalar::int( Scalar::prop( $language, 'is_default' ) ) > 0 ) {
				continue;
			}

			$key   = 'all_str3_translations_' . Scalar::int( Scalar::prop( $language, 'id' ) );
			$bytes = $stored[ $key ] ?? ( wp_using_ext_object_cache() ? self::stored_map_bytes( $cache, Scalar::int( Scalar::prop( $language, 'id' ) ) ) : 0 );

			if ( $bytes <= \PerfLocale\Strings\StringTranslation::MAP_NOTICE_BYTES ) {
				continue;
			}

			$notices[] = sprintf(
				/* translators: 1: language name, 2: size in KB */
				__( 'The string translations for %1$s are %2$s KB; files mode serves them with no size limit.', 'perflocale' ),
				\PerfLocale\Admin\LanguageLabel::get( $language ),
				number_format_i18n( $bytes / 1024 )
			);
		}

		return $notices;
	}

	/**
	 * A language map's size under an external object cache, as MapBuilder::store_size() stored it beside the map.
	 *
	 * @param CacheManager $cache       Cache.
	 * @param int          $language_id Language id.
	 * @return int 0 when none is stored: the screen never reads a map to measure it.
	 */
	private static function stored_map_bytes( CacheManager $cache, int $language_id ): int {
		$stored = $cache->get_cached( \PerfLocale\Strings\StringTranslation::MAP_SIZE_KEY_PREFIX . $language_id, 'perflocale_strings' );

		// Redis Object Cache returns a stored int as its digits.
		if ( is_string( $stored ) && \PerfLocale\Helper::is_ascii_digits( $stored ) ) {
			$stored = (int) $stored;
		}

		return is_int( $stored ) && $stored > 0 ? $stored : 0;
	}

	/**
	 * A stored file path as shown: a full server path in a stored row is mapped as the scanner stores paths now.
	 *
	 * @param string $path Stored file_path.
	 * @return string
	 */
	private static function shown_file_path( string $path ): string {
		require_once __DIR__ . '/../../Util/FilePath.php';

		return \PerfLocale\Util\FilePath::is_absolute( $path ) ? \PerfLocale\Strings\StringScanner::stored_path( $path ) : $path;
	}

	/**
	 * Truncate path.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	private function truncate_path( string $path ): string {
		$path  = self::shown_file_path( $path );
		$parts = explode( '/', $path );

		return count( $parts ) <= 2 ? $path : '.../' . implode( '/', array_slice( $parts, -2 ) );
	}

	/**
	 * Get the path from wp-content for hover tooltip.
	 *
	 * @param string $path Full relative path from ABSPATH.
	 * @return string Path from wp-content/.
	 */
	private function full_path( string $path ): string {
		$path = self::shown_file_path( $path );

		// Marker from WP_CONTENT_DIR: the directory can be renamed, and with WordPress in its own
		// directory the stored path is not ABSPATH-relative.
		$marker = basename( rtrim( (string) WP_CONTENT_DIR, '/\\' ) ) . '/';
		$pos    = strpos( $path, $marker );

		return $pos !== false ? substr( $path, $pos ) : $path;
	}

	/**
	 * Translations the .mo / .l10n.php files already ship, shown as input placeholder hints.
	 *
	 * @param array<int, object> $strings Strings on the current page.
	 * @param array<int, object> $languages Active languages.
	 * @return array<string, string> Key: "{string_id}_{lang_id}", Value: .mo translation.
	 */
	private function get_mo_translation_hints( array $strings, array $languages ): array {
		$hints = [];

		if ( empty( $strings ) || empty( $languages ) ) {
			return $hints;
		}

		$domains_used = [];

		foreach ( $strings as $s ) {
			$domains_used[ $s->domain ] = true;
		}

		foreach ( $languages as $lang ) {
			if ( empty( $lang->locale ) ) {
				continue;
			}

			// switch_to_locale() is false for the current locale (lookups work) and for a locale core
			// has no pack for; there translate() would return the current locale's text, so no hints.
			$switched = switch_to_locale( $lang->locale );

			if ( ! $switched && determine_locale() !== $lang->locale ) {
				continue;
			}

			foreach ( $strings as $s ) {
				$original = $s->original;
				$context  = $s->context ?? '';

				// For _n() strings, context is 'singular' or 'plural' - these
				// are PerfLocale markers, not real gettext contexts.
				if ( $context === '' || $context === 'singular' || $context === 'plural' ) {
					$translated = translate( $original, $s->domain ); // phpcs:ignore WordPress.WP.I18n.LowLevelTranslationFunction, WordPress.WP.I18n.NonSingularStringLiteralText, WordPress.WP.I18n.NonSingularStringLiteralDomain -- Translation plugin must call translate() with dynamic text/domain to show MO hints.
				} elseif ( ! str_ends_with( $context, '(plural)' ) ) {
					$translated = translate_with_gettext_context( $original, $context, $s->domain ); // phpcs:ignore WordPress.WP.I18n.LowLevelTranslationFunction, WordPress.WP.I18n.NonSingularStringLiteralText, WordPress.WP.I18n.NonSingularStringLiteralContext, WordPress.WP.I18n.NonSingularStringLiteralDomain -- Translation plugin must call translate_with_gettext_context() with dynamic text/domain/context to show MO hints.
				} else {
					$translated = translate( $original, $s->domain ); // phpcs:ignore WordPress.WP.I18n.LowLevelTranslationFunction, WordPress.WP.I18n.NonSingularStringLiteralText, WordPress.WP.I18n.NonSingularStringLiteralDomain -- Translation plugin must call translate() with dynamic text/domain to show MO hints.
				}

				if ( $translated !== $original ) {
					$hints[ $s->id . '_' . $lang->id ] = $translated;
				}
			}

			if ( $switched ) {
				restore_previous_locale();
			}
		}

		// For the source language (e.g. EN), the original text IS the translation.
		// Show it as a hint so admins don't think a translation is missing.
		$admin_locale = get_locale();

		foreach ( $languages as $lang ) {
			if ( ! empty( $lang->locale ) && $lang->locale === $admin_locale ) {
				foreach ( $strings as $s ) {
					$key = $s->id . '_' . $lang->id;

					if ( ! isset( $hints[ $key ] ) ) {
						$hints[ $key ] = $s->original;
					}
				}
			}
		}

		return $hints;
	}

	/**
	 * Shortens a string for display without mb_strimwidth().
	 *
	 * Core polyfills mb_substr and mb_strlen but not mb_strimwidth, which fatals without ext-mbstring.
	 *
	 * @param string $text  Text to shorten.
	 * @param int    $limit Maximum length before the ellipsis.
	 * @return string
	 */
	private static function truncate( string $text, int $limit ): string {
		if ( mb_strlen( $text ) <= $limit ) {
			return $text;
		}

		return mb_substr( $text, 0, $limit ) . '...';
	}

}
