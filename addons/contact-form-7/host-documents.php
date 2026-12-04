<?php
/**
 * Post types whose post_content is Contact Form 7's dump of the form's properties, never text to translate
 * (HostDocuments reads this).
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return [ 'wpcf7_contact_form' ];
