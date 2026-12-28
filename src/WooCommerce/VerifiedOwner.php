<?php
/**
 * Who bought a product that has translations.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\WooCommerce;

use PerfLocale\Enum\ObjectType;
use PerfLocale\Plugin;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A purchase of one translation is a purchase of the product, for "verified owner" reviews. Loaded when WooCommerce asks.
 */
final class VerifiedOwner {

	/**
	 * Products bought() is asking WooCommerce about, by site and customer: a question about another product, asked inside
	 * one, still gets its full answer.
	 *
	 * @var array<string, true>
	 */
	private static array $asking = [];

	/**
	 * `woocommerce_pre_customer_bought_product`: a customer who bought any translation bought the product. Null leaves
	 * the asked product itself to WooCommerce, which checks it next.
	 *
	 * @param mixed  $result     Another callback's answer, or null.
	 * @param string $email      Customer email.
	 * @param int    $user_id    Customer's user ID.
	 * @param mixed  $product_id Product asked about.
	 * @return mixed True when a translation was bought, else unchanged.
	 */
	public static function bought( mixed $result, mixed $email, mixed $user_id, mixed $product_id ): mixed {
		$product_id = Scalar::int( $product_id );
		$who        = get_current_blog_id() . '|' . Scalar::int( $user_id ) . '|' . Scalar::str( $email ) . '|';

		if ( null !== $result || isset( self::$asking[ $who . $product_id ] ) || $product_id <= 0 || ( ! $email && ! $user_id ) ) {
			return $result;
		}

		$before = self::$asking;

		try {
			foreach ( Plugin::get_instance()->group_repo()->get_translations( $product_id, ObjectType::Post ) as $link ) {
				$copy = Scalar::int( Scalar::prop( $link, 'object_id' ) );

				if ( $copy <= 0 || $copy === $product_id ) {
					continue;
				}

				self::$asking = $before + [
					$who . $product_id => true,
					$who . $copy       => true,
				];

				if ( wc_customer_bought_product( $email, $user_id, $copy ) ) {
					return true;
				}
			}
		} finally {
			self::$asking = $before;
		}

		return $result;
	}
}
