<?php
/**
 * The hard-exclusion floor: values that never travel between languages, whatever a rule or filter says.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Translation\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The password-hash and WooCommerce product-data checks of the hard-exclusion floor; the 108x line's HardExclusions
 * supersedes this file.
 */
final class HardExclusions {

	/**
	 * WooCommerce's own product data (11.3.2 product and variation data stores, grouped `_children`): flags, codes,
	 * numbers and ids, never text. Its text keys (`_purchase_note`, `_variation_description`) stay translatable.
	 */
	private const PRODUCT_DATA_KEYS = [
		'_visibility', '_sku', '_global_unique_id', '_customs_commodity_code', '_customs_country_of_origin', '_price',
		'_regular_price', '_sale_price', '_sale_price_dates_from', '_sale_price_dates_to', 'total_sales', '_tax_status',
		'_tax_class', '_manage_stock', '_stock', '_stock_status', '_backorders', '_low_stock_amount', '_sold_individually',
		'_weight', '_length', '_width', '_height', '_upsell_ids', '_crosssell_ids', '_default_attributes',
		'_product_attributes', '_virtual', '_downloadable', '_download_limit', '_download_expiry', '_featured',
		'_downloadable_files', '_wc_rating_count', '_wc_average_rating', '_wc_review_count', '_file_paths',
		'_product_image_gallery', '_wc_video_gallery', '_product_version', '_cogs_total_value', '_cogs_value_is_additive',
		'_children',
	];

	/**
	 * Whether a product or variation key is WooCommerce product data, never machine-translated whatever registers it.
	 *
	 * Case-insensitive and unslashed: core unslashes meta keys and MySQL compares them without case.
	 *
	 * @param string $key       Meta key.
	 * @param string $post_type Post type.
	 * @return bool
	 */
	public static function is_product_data_key( string $key, string $post_type ): bool {
		return ( 'product' === $post_type || 'product_variation' === $post_type )
			&& in_array( strtolower( stripslashes( $key ) ), self::PRODUCT_DATA_KEYS, true );
	}

	/**
	 * Whether a value is a WordPress password hash (phpass, bcrypt with or without `$wp`, argon2).
	 *
	 * @param mixed $value Stored value.
	 * @return bool
	 */
	public static function is_password_hash( mixed $value ): bool {
		if ( ! is_string( $value ) || '' === $value || '$' !== $value[0] || strlen( $value ) > 512 ) {
			return false;
		}

		return 1 === preg_match( '/^(?:\$[PH]\$[.\/0-9A-Za-z]{31}|(?:\$wp)?\$2[aby]\$\d{2}\$[.\/0-9A-Za-z]{53}|(?:\$wp)?\$argon2id?\$v=\d+\$m=\d+,t=\d+,p=\d+\$[A-Za-z0-9+\/]+\$[A-Za-z0-9+\/]+)\z/', $value );
	}
}
