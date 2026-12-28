<?php
/**
 * Plain names of background job types.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin\View;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Job type slug to a name a person reads; the slug stays visible next to it on the Jobs page.
 */
final class JobNames {

	/**
	 * Plain name of a job type; an unknown type (an add-on's) shows its slug.
	 *
	 * @param string $type Job type slug.
	 * @return string
	 */
	public static function label( string $type ): string {
		return match ( $type ) {
			'data_import'              => __( 'Import of PerfLocale data', 'perflocale' ),
			'data_export'              => __( 'Export of PerfLocale data', 'perflocale' ),
			'bulk_translate'           => __( 'Machine translation of content', 'perflocale' ),
			'auto_translate'           => __( 'Automatic machine translation', 'perflocale' ),
			'bulk_string_translate'    => __( 'Machine translation of strings', 'perflocale' ),
			'site_translate'           => __( 'Translation of the whole site', 'perflocale' ),
			'string_scan'              => __( 'Scan for strings', 'perflocale' ),
			'wpml_migration'           => __( 'Import from WPML', 'perflocale' ),
			'polylang_migration'       => __( 'Import from Polylang', 'perflocale' ),
			'translatepress_migration' => __( 'Import from TranslatePress', 'perflocale' ),
			'sqlite_group_repair'      => __( 'Repair of string groups', 'perflocale' ),
			'template_refs_backfill'   => __( 'Link templates to their translations', 'perflocale' ),
			'template_refs_fanout'     => __( 'Point template references at translations', 'perflocale' ),
			'wc_stock_check'           => __( 'WooCommerce stock check', 'perflocale' ),
			'wc_stock_align'           => __( 'WooCommerce stock alignment', 'perflocale' ),
			'xliff_import'             => __( 'XLIFF import', 'perflocale' ),
			'content_resync'           => __( 'Update translations from the source', 'perflocale' ),
			'aioseo_text_backfill'     => __( 'Storing translated SEO texts for AIOSEO', 'perflocale' ),
			'global_fields_sync'       => __( 'Sync of shared fields', 'perflocale' ),
			default                    => '' !== $type ? $type : __( 'Background job', 'perflocale' ),
		};
	}
}
