<?php
/**
 * Post types whose post_content is WPForms' own form definition, never text to translate (HostDocuments reads this).
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return [ 'wpforms' ];
