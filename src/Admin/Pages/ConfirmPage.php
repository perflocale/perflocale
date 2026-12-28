<?php
/**
 * The read-only confirm page of an acting admin link.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin\Pages;

use PerfLocale\Admin\PostGate;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * admin.php?page=perflocale-confirm&op=<op>&<target>: names the item and posts the bound nonce to the handler.
 * A GET here changes nothing; the capability is checked before a nonce is minted for the action PostGate builds.
 *
 * @internal
 * @phpstan-type Page array{can: bool, title: string, lead: string, facts: array<string, string>, note: string, button: string, danger: bool, action: string, nonce: string, back: string, fields: array<string, string>, cancel: array{nonce: string, fields: array<string, string>}|null}
 */
final class ConfirmPage {

	/** Admin page slug. */
	public const SLUG = 'perflocale-confirm';

	/**
	 * Target query keys per operation, in nonce order.
	 */
	private const TARGETS = [
		'set_default'              => [ 'language_id' ],
		'export_download'          => [ 'job' ],
		'regenerate'               => [],
		'reset_breaker'            => [ 'key' ],
		'create_translation'       => [ 'source_id', 'target_lang' ],
		'create_term_translation'  => [ 'source_id', 'taxonomy', 'target_lang' ],
		'addon_retry'              => [ 'addon' ],
		'upgrade_retry'            => [ 'return' ],
		'resync'                   => [ 'post', 'lang', 'return' ],
		'resync_start'             => [ 'token' ],
		'resync_cancel'            => [ 'token' ],
		'resync_from_now'          => [ 'translation', 'source', 'lang' ],
		'job_retry'                => [ 'job' ],
		'job_delete'               => [ 'job' ],
		'import_replace'           => [ 'upload' ],
		'import_replace_cancel'    => [ 'upload' ],
		'po_import_replace'        => [ 'upload' ],
		'po_import_replace_cancel' => [ 'upload' ],
		'migrate_wpml'             => [],
		'migrate_polylang'         => [],
		'migrate_translatepress'   => [],
		'rates_sync'               => [],
	];

	/**
	 * The operation's page, set on load-{hook} before any output.
	 *
	 * @var Page|null
	 */
	private static ?array $page = null;

	/**
	 * The confirm page address of an operation on its target (no nonce in it).
	 *
	 * @param string                    $op     Operation.
	 * @param array<string, int|string> $target Target values by key.
	 * @param array<string, int>        $back   Page numbers of the list the link is on.
	 * @return string
	 */
	public static function url( string $op, array $target = [], array $back = [] ): string {
		$args = [
			'page' => self::SLUG,
			'op'   => $op,
		];

		foreach ( self::TARGETS[ $op ] ?? [] as $key ) {
			$args[ $key ] = (string) ( $target[ $key ] ?? '' );
		}

		return admin_url( 'admin.php?' . http_build_query( $args + $back, '', '&', PHP_QUERY_RFC3986 ) );
	}

	/**
	 * `load-{hook}`: resolve the operation; 403 before output when the user may not act on the target.
	 *
	 * @return void
	 */
	public static function load(): void {
		self::$page = null;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- A read-only page; sanitize_key(), then matched against a fixed list.
		$op   = sanitize_key( Scalar::str( wp_unslash( $_GET['op'] ?? '' ) ) );
		$page = isset( self::TARGETS[ $op ] ) ? self::describe( $op ) : null;

		if ( null === $page ) {
			wp_die( esc_html__( 'This link is not valid any more. Go back and use the button on the page.', 'perflocale' ), '', [ 'response' => 404, 'back_link' => true ] );
		}

		if ( true !== $page['can'] ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'perflocale' ), '', [ 'response' => 403 ] );
		}

		self::$page = $page;
		$GLOBALS['title'] = $page['title']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Core's screen title for this hidden page.
	}

	/**
	 * Render the page.
	 *
	 * @return void
	 */
	public static function render(): void {
		$page = self::$page;

		if ( null === $page ) {
			return;
		}

		$danger = ! empty( $page['danger'] );
		?>
		<div class="wrap perflocale-confirm">
			<h1><?php echo esc_html( $page['title'] ); ?></h1>
			<hr class="wp-header-end">
			<div class="perflocale-confirm__card<?php echo $danger ? ' is-danger' : ''; ?>">
				<p class="perflocale-confirm__lead"><?php echo esc_html( $page['lead'] ); ?></p>
				<?php if ( [] !== $page['facts'] ) : ?>
					<dl class="perflocale-confirm__facts">
						<?php foreach ( $page['facts'] as $label => $value ) : ?>
							<dt><?php echo esc_html( $label ); ?></dt>
							<dd><?php echo esc_html( $value ); ?></dd>
						<?php endforeach; ?>
					</dl>
				<?php endif; ?>
				<?php if ( '' !== $page['note'] ) : ?>
					<p class="perflocale-confirm__note"><?php echo esc_html( $page['note'] ); ?></p>
				<?php endif; ?>
				<form method="post" action="<?php echo esc_url( $page['action'] ); ?>" class="perflocale-confirm__form">
					<?php wp_nonce_field( $page['nonce'], '_wpnonce', false ); ?>
					<input type="hidden" name="_wp_http_referer" value="<?php echo esc_attr( $page['back'] ); ?>">
					<?php foreach ( $page['fields'] as $name => $value ) : ?>
						<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>">
					<?php endforeach; ?>
					<div class="perflocale-confirm__actions">
						<button type="submit" class="button button-primary<?php echo $danger ? ' perflocale-confirm__danger' : ''; ?>"><?php echo esc_html( $page['button'] ); ?></button>
						<?php if ( null !== $page['cancel'] ) : ?>
							<button type="submit" class="button" form="perflocale-confirm-cancel"><?php esc_html_e( 'Cancel', 'perflocale' ); ?></button>
						<?php else : ?>
							<a class="button" href="<?php echo esc_url( $page['back'] ); ?>"><?php esc_html_e( 'Cancel', 'perflocale' ); ?></a>
						<?php endif; ?>
					</div>
				</form>
				<?php if ( null !== $page['cancel'] ) : ?>
					<form method="post" action="<?php echo esc_url( $page['action'] ); ?>" id="perflocale-confirm-cancel">
						<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( $page['cancel']['nonce'] ) ); ?>">
						<?php foreach ( $page['cancel']['fields'] as $name => $value ) : ?>
							<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>">
						<?php endforeach; ?>
					</form>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * The page of an operation on this request's target, for a screen that draws its own confirm card.
	 *
	 * @param string $op Operation.
	 * @return Page|null Null when the operation is unknown or its target is missing.
	 */
	public static function page( string $op ): ?array {
		return isset( self::TARGETS[ $op ] ) ? self::describe( $op ) : null;
	}

	/**
	 * One target value from the address, cleaned as its handler cleans it.
	 *
	 * @param string $key Query key.
	 * @return string
	 */
	private static function arg( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only page; sanitised per key below.
		$raw = Scalar::str( wp_unslash( $_GET[ $key ] ?? '' ) );

		return match ( $key ) {
			'language_id', 'source_id' => (string) absint( $raw ),
			'key'                      => (string) preg_replace( '/[^a-z0-9_-]+/', '_', strtolower( sanitize_text_field( $raw ) ) ),
			default                    => sanitize_key( $raw ),
		};
	}

	/**
	 * An id from the address, read as the ReSync handlers read it.
	 *
	 * @param string $key Query key.
	 * @return int
	 */
	private static function id( string $key ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only page; Scalar::int() is the sanitiser.
		return max( 0, Scalar::int( wp_unslash( $_GET[ $key ] ?? 0 ) ) );
	}

	/**
	 * A language's name as the lists show it; the code when the site has no such language.
	 *
	 * @param string $slug Language slug.
	 * @return string
	 */
	private static function language( string $slug ): string {
		$row = \PerfLocale\Plugin::get_instance()->lang_repo()->find_by_slug( $slug );

		return null === $row ? strtoupper( $slug ) : \PerfLocale\Admin\LanguageLabel::get( $row );
	}

	/**
	 * The screen a page opened from any admin screen goes back to: `return` when it is on this site, else the Dashboard.
	 *
	 * @return string
	 */
	private static function return_url(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only page; wp_validate_redirect() is the sanitiser.
		$raw = Scalar::str( wp_unslash( $_GET['return'] ?? '' ) );
		$url = '' !== $raw ? wp_validate_redirect( $raw, '' ) : '';

		return '' !== $url ? $url : admin_url();
	}

	/**
	 * The page of an operation: can, title, lead, facts, note, button, danger, action, nonce, back, body fields; null when
	 * the target is missing.
	 *
	 * @param string $op Operation.
	 * @return Page|null
	 */
	private static function describe( string $op ): ?array {
		$base = [
			'facts'  => [],
			'note'   => '',
			'danger' => false,
			'fields' => [],
			'cancel' => null,
		];

		switch ( $op ) {
			case 'set_default':
				$id   = (int) self::arg( 'language_id' );
				$can  = current_user_can( 'perflocale_manage_languages' );
				$repo = $can && $id > 0 ? new \PerfLocale\Database\Repository\LanguageRepository( \PerfLocale\Plugin::get_instance()->cache() ) : null;
				$lang = null !== $repo ? $repo->find( $id ) : null;
				$old  = null !== $repo ? $repo->get_default() : null;

				if ( $can && null === $lang ) {
					return null;
				}

				$name = null !== $lang ? \PerfLocale\Admin\LanguageLabel::get( $lang ) : '';

				return [
					'can'    => $can,
					'title'  => __( 'Change the default language', 'perflocale' ),
					/* translators: %s: language name. */
					'lead'   => sprintf( __( 'Make %s the default language of this site?', 'perflocale' ), $name ),
					'facts'  => [
						__( 'Current default', 'perflocale' ) => null !== $old ? \PerfLocale\Admin\LanguageLabel::get( $old ) : '-',
						__( 'New default', 'perflocale' )     => $name,
					],
					'note'   => __( 'The addresses of both languages change, and the front page shows the new default\'s version.', 'perflocale' ),
					/* translators: %s: language name. */
					'button' => sprintf( __( 'Make %s the default', 'perflocale' ), $name ),
					'action' => add_query_arg( [ 'page' => 'perflocale-languages', 'action' => 'set_default', 'language_id' => $id ], admin_url( 'admin.php' ) ),
					'nonce'  => PostGate::action( 'set_default', $id ),
					'back'   => admin_url( 'admin.php?page=perflocale-languages' ),
				] + $base;

			case 'export_download':
				// No row read before the capabilities (the page is open to every logged-in user).
				$job_id = self::arg( 'job' );
				$job    = '' !== $job_id && \PerfLocale\Admin\BackupAccess::may_export() ? self::read_job( $job_id ) : null;
				$can    = is_array( $job ) && \PerfLocale\Background\JobAccess::may_handle( $job ) && \PerfLocale\Background\JobAccess::may_download( $job );

				if ( $can && ( 'data_export' !== ( $job['type'] ?? '' ) || 'complete' !== ( $job['status'] ?? '' ) ) ) {
					return null;
				}

				return [
					'can'    => $can,
					'title'  => __( 'Download the export', 'perflocale' ),
					'lead'   => __( 'Download the export file of this job.', 'perflocale' ),
					'facts'  => [ __( 'Job', 'perflocale' ) => $job_id ],
					'note'   => __( 'The file is deleted from the server after this download.', 'perflocale' ),
					'button' => __( 'Download', 'perflocale' ),
					'action' => add_query_arg( [ 'page' => 'perflocale-jobs', 'perflocale_export_download' => $job_id ], admin_url( 'admin.php' ) ),
					'nonce'  => PostGate::action( 'export_download', $job_id ),
					'back'   => \PerfLocale\Admin\View\Ui::page_url( 'perflocale-jobs', JobsPage::pages() ),
				] + $base;

			case 'regenerate':
				return [
					'can'    => current_user_can( 'manage_options' ),
					'title'  => __( 'Regenerate translation files', 'perflocale' ),
					'lead'   => __( 'Rebuild the translation files of every language from the saved string translations?', 'perflocale' ),
					'note'   => __( 'Translations whose source text changed are reconnected first. This can take a while on a large site.', 'perflocale' ),
					'button' => __( 'Regenerate files', 'perflocale' ),
					'action' => admin_url( 'admin.php?page=perflocale-settings&tab=performance&perflocale_regenerate=1' ),
					'nonce'  => PostGate::action( 'regenerate' ),
					'back'   => admin_url( 'admin.php?page=perflocale-settings&tab=performance' ),
				] + $base;

			case 'reset_breaker':
				$key = self::arg( 'key' );

				if ( '' === $key ) {
					return null;
				}

				return [
					'can'    => current_user_can( 'manage_options' ),
					'title'  => __( 'Reset a circuit breaker', 'perflocale' ),
					'lead'   => __( 'Allow calls to this service again now, instead of after the cooldown?', 'perflocale' ),
					'facts'  => [ __( 'Breaker', 'perflocale' ) => $key ],
					'note'   => __( 'Reset it only after you checked that the service works again.', 'perflocale' ),
					'button' => __( 'Reset breaker', 'perflocale' ),
					'action' => add_query_arg( [ 'action' => 'perflocale_reset_breaker', 'key' => $key ], admin_url( 'admin-post.php' ) ),
					'nonce'  => PostGate::action( 'reset_breaker', $key ),
					'back'   => admin_url( 'site-health.php' ),
				] + $base;

			case 'create_translation':
				$source = (int) self::arg( 'source_id' );
				$lang   = self::arg( 'target_lang' );
				$can    = $source > 0 && current_user_can( 'perflocale_translate' ) && \PerfLocale\Helper::user_can_edit_object( $source );

				if ( $source <= 0 || '' === $lang ) {
					return null;
				}

				$plugin = \PerfLocale\Plugin::get_instance();
				$mt     = $can && (bool) $plugin->settings()->get( 'mt_auto_translate_on_create', false ) && \PerfLocale\MachineTranslation\MtOnCreate::in_scope( $plugin->settings(), $lang );
				$title  = $can ? get_the_title( $source ) : '';
				$back   = $can ? get_edit_post_link( $source, 'raw' ) : '';

				return [
					'can'    => $can,
					'title'  => __( 'Create a translation', 'perflocale' ),
					/* translators: 1: language name, 2: post title. */
					'lead'   => sprintf( __( 'Create the %1$s translation of "%2$s"?', 'perflocale' ), self::language( $lang ), $title ),
					'note'   => $mt ? __( 'The copy is machine-translated: your translation provider may charge for it.', 'perflocale' ) : '',
					'button' => __( 'Create translation', 'perflocale' ),
					'action' => add_query_arg( [ 'action' => 'perflocale_create_translation', 'source_id' => $source, 'target_lang' => $lang ], admin_url( 'admin-post.php' ) ),
					'nonce'  => PostGate::action( 'create_translation', $source, $lang ),
					'back'   => is_string( $back ) && '' !== $back ? $back : admin_url( 'admin.php?page=perflocale-translations' ),
				] + $base;

			case 'create_term_translation':
				$source   = (int) self::arg( 'source_id' );
				$taxonomy = self::arg( 'taxonomy' );
				$lang     = self::arg( 'target_lang' );

				if ( $source <= 0 || '' === $taxonomy || '' === $lang ) {
					return null;
				}

				$can  = current_user_can( 'perflocale_translate' ) && current_user_can( 'edit_term', $source );
				$term = $can ? get_term( $source, $taxonomy ) : null;
				$back = $can ? get_edit_term_link( $source, $taxonomy ) : '';

				return [
					'can'    => $can,
					'title'  => __( 'Create a translation', 'perflocale' ),
					/* translators: 1: language name, 2: term name. */
					'lead'   => sprintf( __( 'Create the %1$s translation of "%2$s"?', 'perflocale' ), self::language( $lang ), $term instanceof \WP_Term ? $term->name : '' ),
					'button' => __( 'Create translation', 'perflocale' ),
					'action' => add_query_arg( [ 'action' => 'perflocale_create_term_translation', 'source_id' => $source, 'taxonomy' => $taxonomy, 'target_lang' => $lang ], admin_url( 'admin-post.php' ) ),
					'nonce'  => PostGate::action( 'create_term_translation', $source, $taxonomy, $lang ),
					'back'   => is_string( $back ) && '' !== $back ? $back : admin_url( 'edit-tags.php?taxonomy=' . $taxonomy ),
				] + $base;

			case 'addon_retry':
				$id = self::arg( 'addon' );

				if ( '' === $id ) {
					return null;
				}

				return [
					'can'    => current_user_can( 'manage_options' ),
					'title'  => __( 'Retry a paused add-on', 'perflocale' ),
					'lead'   => __( 'Load this add-on again? It was paused after it failed to start several times.', 'perflocale' ),
					'facts'  => [ __( 'Add-on', 'perflocale' ) => $id ],
					'note'   => __( 'If it still fails to start, it is paused again.', 'perflocale' ),
					'button' => __( 'Retry add-on', 'perflocale' ),
					'action' => add_query_arg( [ 'page' => 'perflocale', 'perflocale_retry_addon' => $id ], admin_url( 'admin.php' ) ),
					'nonce'  => PostGate::action( 'addon_retry', $id ),
					'back'   => admin_url( 'admin.php?page=perflocale' ),
				] + $base;

			case 'upgrade_retry':
				return [
					'can'    => current_user_can( \PerfLocale\Admin\UpgradeNotice::capability() ),
					'title'  => __( 'Retry the database upgrade', 'perflocale' ),
					'lead'   => __( 'Run the pending PerfLocale database upgrade steps again now?', 'perflocale' ),
					'note'   => __( 'Make a database backup first if you have not.', 'perflocale' ),
					'button' => __( 'Retry upgrade', 'perflocale' ),
					'action' => add_query_arg( 'action', \PerfLocale\Admin\UpgradeNotice::ACTION, admin_url( 'admin-post.php' ) ),
					'nonce'  => PostGate::action( 'upgrade_retry' ),
					'back'   => self::return_url(),
				] + $base;

			case 'resync':
				$post_id = self::id( 'post' );
				$return  = self::arg( 'return' );

				if ( $post_id <= 0 ) {
					return null;
				}

				return [
					'can'    => \PerfLocale\Admin\ResyncEntry::may_resync( $post_id, self::arg( 'lang' ) ),
					'title'  => __( 'Resync from source', 'perflocale' ),
					'lead'   => \PerfLocale\Admin\ResyncEntry::resync_detail( $post_id, self::arg( 'lang' ) ),
					'note'   => __( 'The translation is updated from the current source. A run that needs an estimate shows it before it starts.', 'perflocale' ),
					'button' => __( 'Resync from source', 'perflocale' ),
					'action' => add_query_arg( [ 'action' => 'perflocale_resync', 'post' => $post_id, 'lang' => self::arg( 'lang' ), 'return' => $return ], admin_url( 'admin-post.php' ) ),
					'nonce'  => \PerfLocale\Admin\ResyncLinks::action( $post_id, self::arg( 'lang' ) ),
					'back'   => \PerfLocale\Admin\ResyncEntry::back_url( in_array( $return, [ 'edit', 'translations' ], true ) ? $return : 'referer', $post_id ),
				] + $base;

			case 'resync_start':
			case 'resync_cancel':
				$token = \PerfLocale\Resync\RunRequest::valid_token( self::arg( 'token' ) );

				if ( '' === $token ) {
					return null;
				}

				$start = 'resync_start' === $op;

				return [
					'can'    => \PerfLocale\Admin\ResyncEntry::may_run( $token, $start ),
					'title'  => $start ? __( 'Start the run', 'perflocale' ) : __( 'Cancel the run', 'perflocale' ),
					'lead'   => $start ? __( 'Start the work the estimate showed?', 'perflocale' ) : __( 'Drop this estimate without running it?', 'perflocale' ),
					'button' => $start ? __( 'Start', 'perflocale' ) : __( 'Cancel the run', 'perflocale' ),
					'action' => add_query_arg( [ 'action' => 'perflocale_' . $op, 'token' => $token ], admin_url( 'admin-post.php' ) ),
					'nonce'  => PostGate::action( $op, $token ),
					'back'   => \PerfLocale\Admin\ResyncEntry::back_url( 'referer', 0 ),
				] + $base;

			case 'resync_from_now':
				$translation_id = self::id( 'translation' );

				if ( $translation_id <= 0 ) {
					return null;
				}

				return [
					'can'    => \PerfLocale\Admin\ResyncEntry::may_from_now( $translation_id ),
					'title'  => __( 'Track changes from now', 'perflocale' ),
					'lead'   => __( 'Record the current source as the starting point of this translation?', 'perflocale' ),
					'note'   => __( 'The translation itself does not change.', 'perflocale' ),
					'button' => __( 'Track changes from now', 'perflocale' ),
					'action' => add_query_arg( [ 'action' => \PerfLocale\Admin\ResyncEntry::FROM_NOW, 'translation' => $translation_id, 'source' => self::id( 'source' ), 'lang' => self::id( 'lang' ) ], admin_url( 'admin-post.php' ) ),
					'nonce'  => PostGate::action( 'resync_from_now', $translation_id ),
					'back'   => \PerfLocale\Admin\ResyncEntry::back_url( 'referer', 0 ),
				] + $base;

			case 'job_retry':
			case 'job_delete':
				$job_id = self::arg( 'job' );
				$job    = self::job( $job_id );
				$retry  = 'job_retry' === $op;

				if ( null !== $job && ! in_array( $job['status'] ?? '', $retry ? [ 'failed', 'canceled' ] : [ 'complete', 'failed', 'canceled' ], true ) ) {
					return null;
				}

				return [
					'can'    => null !== $job && ( $retry ? \PerfLocale\Background\JobAccess::may_retry( $job ) : \PerfLocale\Background\JobAccess::may_delete( $job ) ),
					'title'  => $retry ? __( 'Retry the job', 'perflocale' ) : __( 'Delete the job', 'perflocale' ),
					'lead'   => $retry ? __( 'Queue this job again?', 'perflocale' ) : __( 'Delete this job from the list?', 'perflocale' ),
					'facts'  => [
						__( 'Job', 'perflocale' )  => $job_id,
						__( 'Type', 'perflocale' ) => \PerfLocale\Util\Scalar::str( $job['type'] ?? '' ),
					],
					'note'   => $retry ? ( \PerfLocale\Background\JobAccess::carries_file( \PerfLocale\Util\Scalar::str( $job['type'] ?? '' ) )
						? __( 'It runs with your permissions. The file keeps the permissions of the person who uploaded it.', 'perflocale' )
						: __( 'It runs with your permissions. Paid work it repeats, such as machine translation, may be charged again.', 'perflocale' ) ) : __( 'Its log and result are deleted too. This cannot be undone.', 'perflocale' ),
					'button' => $retry ? __( 'Retry job', 'perflocale' ) : __( 'Delete job', 'perflocale' ),
					'danger' => ! $retry,
					'action' => add_query_arg(
						[
							'action' => 'perflocale_' . $op,
							'job'    => $job_id,
						],
						admin_url( 'admin-post.php' )
					),
					'nonce'  => PostGate::action( $op, $job_id ),
					'back'   => \PerfLocale\Admin\View\Ui::page_url( 'perflocale-jobs', JobsPage::pages() ),
				] + $base;

			case 'import_replace':
			case 'import_replace_cancel':
				$pending = self::arg( 'upload' );
				$staged  = '' !== $pending && \PerfLocale\Admin\BackupAccess::may_import() ? \PerfLocale\Admin\AdminForms::import_replace_pending( $pending ) : null;
				$bytes   = null !== $staged ? (int) filesize( $staged['path'] ) : 0;

				if ( '' === $pending ) {
					return null;
				}

				return [
					'can'    => null !== $staged,
					'title'  => __( 'Replace this site\'s data', 'perflocale' ),
					'lead'   => __( 'Import the file in Replace mode?', 'perflocale' ),
					'facts'  => [ __( 'File size', 'perflocale' ) => (string) size_format( $bytes ) ],
					'note'   => __( 'Replace clears this site\'s PerfLocale rows for each section the file carries before loading it, and applies the file\'s settings. This cannot be undone.', 'perflocale' ),
					'button' => __( 'Replace and import', 'perflocale' ),
					'danger' => true,
					'action' => admin_url( 'admin.php?page=perflocale-settings&tab=export-import' ),
					'nonce'  => PostGate::action( 'import_replace', $pending ),
					'back'   => admin_url( 'admin.php?page=perflocale-settings&tab=export-import' ),
					'fields' => [
						'perflocale_action'         => 'import_replace',
						'perflocale_import_pending' => $pending,
					],
					// Cancel deletes the staged file now, not at its cleanup event.
					'cancel' => [
						'nonce'  => PostGate::action( 'import_replace_cancel', $pending ),
						'fields' => [
							'perflocale_action'         => 'import_replace_cancel',
							'perflocale_import_pending' => $pending,
						],
					],
				] + $base;

			case 'po_import_replace':
			case 'po_import_replace_cancel':
				$pending = self::arg( 'upload' );
				$can     = current_user_can( 'perflocale_import_export' );
				$staged  = '' !== $pending && $can ? \PerfLocale\Admin\AdminForms::po_replace_pending( $pending ) : null;
				$strings = admin_url( 'admin.php?page=perflocale-strings' );

				if ( '' === $pending ) {
					return null;
				}

				if ( $can && null === $staged ) {
					wp_die(
						esc_html( \PerfLocale\Admin\AdminForms::replace_gone_message() ),
						'',
						[
							'response'  => 410,
							'back_link' => true,
						]
					);
				}

				$lang  = null !== $staged ? ( new \PerfLocale\Database\Repository\LanguageRepository( \PerfLocale\Plugin::get_instance()->cache() ) )->find_by_slug( $staged['lang'] ) : null;
				$count = $staged['unlisted'] ?? 0;
				$links = $staged['links'] ?? 0;

				if ( $count > 0 ) {
					/* translators: %s: number of translations. */
					$lead = sprintf( _n( '%s translation that is not in this file will be deleted. This cannot be undone.', '%s translations that are not in this file will be deleted. This cannot be undone.', $count, 'perflocale' ), number_format_i18n( $count ) );
				} elseif ( $links > 0 ) {
					/* translators: %s: number of texts. */
					$lead = sprintf( _n( '%s text that is not in this file is marked as translated but has no translation. The mark will be removed. This cannot be undone.', '%s texts that are not in this file are marked as translated but have no translation. The marks will be removed. This cannot be undone.', $links, 'perflocale' ), number_format_i18n( $links ) );
				} else {
					$lead = __( 'No translations will be deleted. The translations in this file replace the stored ones. This cannot be undone.', 'perflocale' );
				}

				return [
					'can'    => null !== $staged,
					/* translators: %s: language name. */
					'title'  => sprintf( __( 'Replace the %s translations?', 'perflocale' ), null !== $lang ? \PerfLocale\Admin\LanguageLabel::get( $lang ) : ( $staged['lang'] ?? '' ) ),
					'lead'   => $lead,
					// The plugins and themes of the file, named as in the Strings screen's Domain column.
					'facts'  => [ __( 'Domain', 'perflocale' ) => implode( ', ', array_map( [ \PerfLocale\Strings\Domains::class, 'label' ], $staged['domains'] ?? [] ) ) ],
					'button' => __( 'Replace translations', 'perflocale' ),
					'danger' => true,
					'action' => $strings,
					'nonce'  => PostGate::action( 'po_import_replace', $pending ),
					'back'   => $strings,
					'fields' => [
						'perflocale_strings_action' => 'po_import_replace',
						'perflocale_po_pending'     => $pending,
					],
					// Cancel deletes the staged file now, not at its cleanup event.
					'cancel' => [
						'nonce'  => PostGate::action( 'po_import_replace_cancel', $pending ),
						'fields' => [
							'perflocale_strings_action' => 'po_import_replace_cancel',
							'perflocale_po_pending'     => $pending,
						],
					],
				] + $base;

			case 'migrate_wpml':
			case 'migrate_polylang':
			case 'migrate_translatepress':
				$tab    = admin_url( 'admin.php?page=perflocale-settings&tab=export-import' );
				$source = [
					'migrate_wpml'           => [ __( 'Import from WPML', 'perflocale' ), __( 'Import all translations from WPML?', 'perflocale' ) ],
					'migrate_polylang'       => [ __( 'Import from Polylang', 'perflocale' ), __( 'Import all translations from Polylang?', 'perflocale' ) ],
					'migrate_translatepress' => [ __( 'Import from TranslatePress', 'perflocale' ), __( 'Import all translations from TranslatePress? This may take a few minutes for large sites.', 'perflocale' ) ],
				][ $op ];

				return [
					'can'    => current_user_can( 'manage_options' ),
					'title'  => $source[0],
					'lead'   => $source[1],
					'button' => $source[0],
					'action' => $tab,
					'nonce'  => PostGate::action( $op ),
					'back'   => $tab,
					'fields' => [ 'perflocale_action' => $op ],
				] + $base;

			case 'rates_sync':
				if ( ! class_exists( 'WooCommerce' ) ) {
					return null;
				}

				return [
					'can'    => current_user_can( 'manage_options' ),
					'title'  => __( 'Sync exchange rates', 'perflocale' ),
					'lead'   => __( 'Fetch new exchange rates from the provider now?', 'perflocale' ),
					'note'   => __( 'Prices in other currencies use the new rates at once. A rate marked Manual is kept.', 'perflocale' ),
					'button' => __( 'Sync Now', 'perflocale' ),
					'action' => add_query_arg( 'action', 'perflocale_sync_rates', admin_url( 'admin-post.php' ) ),
					'nonce'  => PostGate::action( 'rates_sync' ),
					'back'   => admin_url( 'admin.php?page=perflocale-settings&tab=integrations&subtab=woocommerce' ),
				] + $base;
		}

		return null;
	}

	/**
	 * A job row the user may handle, read only for an id the store accepts; null otherwise.
	 *
	 * @param string $job_id Job id.
	 * @return array<string, mixed>|null
	 */
	private static function job( string $job_id ): ?array {
		if ( '' === $job_id || ! \PerfLocale\Background\JobState::is_safe_id( $job_id ) || ! current_user_can( 'perflocale_translate' ) ) {
			return null;
		}

		$job = self::read_job( $job_id );

		return null !== $job && \PerfLocale\Background\JobAccess::may_handle( $job ) ? $job : null;
	}

	/**
	 * A job row, null when there is none; a failed read dies as busy (503), as the handler's.
	 *
	 * @param string $job_id Job id.
	 * @return array<string, mixed>|null
	 */
	private static function read_job( string $job_id ): ?array {
		$job = \PerfLocale\Background\JobState::read( $job_id );

		if ( false === $job ) {
			wp_die( esc_html__( 'The job could not be read or deleted right now. Try again in a moment.', 'perflocale' ), '', [ 'response' => 503, 'back_link' => true ] );
		}

		return $job;
	}
}
