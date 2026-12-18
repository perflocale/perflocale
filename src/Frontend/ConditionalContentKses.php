<?php
/**
 * ConditionalContent's output escaping, loaded when a conditional block or shortcode renders content.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The post allowlist extended for core block output; a tag the site allows as true keeps no attributes.
 *
 * @internal
 */
final class ConditionalContentKses {

	/**
	 * Escape wrapped content on output with the post allowlist extended for core block output.
	 *
	 * Not wp_kses_post(): it strips iframes (oEmbeds), inline SVG and srcset.
	 * See docs-ai/11-code-rationale.md, "ConditionalContent: output allowlist".
	 *
	 * @param string $content Rendered inner content.
	 * @return string Escaped content.
	 */
	public static function kses_content( string $content ): string {
		if ( $content === '' ) {
			return '';
		}

		/** @var array<string, array<string, mixed>|bool> $site Core's shape: a tag's attributes, or true for none. */
		$site    = wp_kses_allowed_html( 'post' );
		$allowed = $site;

		// Attributes core puts on block wrappers; wp_kses() allows data-* on its own.
		$common = [
			'class'            => true,
			'id'               => true,
			'style'            => true,
			'title'            => true,
			'role'             => true,
			'lang'             => true,
			'dir'              => true,
			'hidden'           => true,
			'tabindex'         => true,
			'aria-label'       => true,
			'aria-labelledby'  => true,
			'aria-describedby' => true,
			'aria-hidden'      => true,
		];

		// oEmbed / embed block output.
		$allowed['iframe'] = [
			'src'             => true,
			'width'           => true,
			'height'          => true,
			'frameborder'     => true,
			'marginwidth'     => true,
			'marginheight'    => true,
			'scrolling'       => true,
			'allow'           => true,
			'allowfullscreen' => true,
			'loading'         => true,
			'name'            => true,
			'referrerpolicy'  => true,
			'sandbox'         => true,
		] + $common;

		// Responsive images and modern loading hints.
		// wp_kses_attr() allows a tag set to true (no attributes).
		$allowed['img'] = ( is_array( $allowed['img'] ?? null ) ? $allowed['img'] : [] ) + [
			'srcset'        => true,
			'sizes'         => true,
			'decoding'      => true,
			'fetchpriority' => true,
			'loading'       => true,
		] + $common;

		// <picture>/<source> and media tracks.
		$allowed['picture'] = $common;
		$allowed['source']  = [
			'src'    => true,
			'srcset' => true,
			'sizes'  => true,
			'type'   => true,
			'media'  => true,
		] + $common;
		$allowed['track']   = [
			'src'     => true,
			'kind'    => true,
			'srclang' => true,
			'label'   => true,
			'default' => true,
		] + $common;

		// Inline SVG (icons in custom HTML / theme blocks).
		$svg_common = [
			'xmlns'               => true,
			'viewbox'             => true,
			'width'               => true,
			'height'              => true,
			'fill'                => true,
			'stroke'              => true,
			'stroke-width'        => true,
			'stroke-linecap'      => true,
			'stroke-linejoin'     => true,
			'opacity'             => true,
			'transform'           => true,
			'focusable'           => true,
			'preserveaspectratio' => true,
		] + $common;

		foreach ( [ 'svg', 'g', 'defs', 'title', 'desc', 'use', 'symbol', 'mask', 'clippath' ] as $tag ) {
			$allowed[ $tag ] = $svg_common + [
				'href'       => true,
				'xlink:href' => true,
			];
		}

		$allowed['path']     = $svg_common + [
			'd'         => true,
			'fill-rule' => true,
			'clip-rule' => true,
		];
		$allowed['circle']   = $svg_common + [
			'cx' => true,
			'cy' => true,
			'r'  => true,
		];
		$allowed['ellipse']  = $svg_common + [
			'cx' => true,
			'cy' => true,
			'rx' => true,
			'ry' => true,
		];
		$allowed['rect']     = $svg_common + [
			'x'  => true,
			'y'  => true,
			'rx' => true,
			'ry' => true,
		];
		$allowed['line']     = $svg_common + [
			'x1' => true,
			'y1' => true,
			'x2' => true,
			'y2' => true,
		];
		$allowed['polyline'] = $svg_common + [ 'points' => true ];
		$allowed['polygon']  = $svg_common + [ 'points' => true ];

		// A tag the site allows as true or false keeps no attributes (wp_kses_attr()).
		$allowed = array_filter( $site, 'is_bool' ) + $allowed;

		/**
		 * Filter the allowlist that escapes conditional-content output.
		 *
		 * @hook perflocale/conditional_content/allowed_html
		 *
		 * @param array<string, array<string, mixed>|bool> $allowed Allowed HTML, wp_kses() shape (true: the tag, no attributes).
		 * @param string                             $content Content being escaped.
		 */
		$allowed = (array) apply_filters( 'perflocale/conditional_content/allowed_html', $allowed, $content );

		// Core does not list `xlink:href` as a URI attribute, so wp_kses() would keep `javascript:` in it.
		$uri_attributes = [ self::class, 'with_xlink_href' ];
		$listed_here    = false === has_filter( 'wp_kses_uri_attributes', $uri_attributes );

		if ( $listed_here ) {
			add_filter( 'wp_kses_uri_attributes', $uri_attributes );
		}

		try {
			return wp_kses( $content, $allowed ); // @phpstan-ignore argument.type (wp_kses_attr() reads true as the tag with no attributes)
		} finally {
			if ( $listed_here ) {
				remove_filter( 'wp_kses_uri_attributes', $uri_attributes );
			}
		}
	}

	/**
	 * Adds `xlink:href` to `wp_kses_uri_attributes` while kses_content() runs.
	 *
	 * @internal
	 *
	 * @param mixed $attributes URI attribute names.
	 * @return array<int, string>
	 */
	public static function with_xlink_href( mixed $attributes ): array {
		$attributes = is_array( $attributes ) ? array_values( array_filter( $attributes, 'is_string' ) ) : [];

		if ( ! in_array( 'xlink:href', $attributes, true ) ) {
			$attributes[] = 'xlink:href';
		}

		return $attributes;
	}
}
