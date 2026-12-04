<?php
/**
 * URL bases suggestions contract.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Contract;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Where a provider's bases come from in its translation files, so PerfLocale can suggest them per language.
 *
 * Optional, beside UrlBasesProvider. PerfLocale 1.0.8 has no such interface: load a class that implements it only
 * when `interface_exists( \PerfLocale\Contract\UrlBasesSuggestions::class )` is true.
 *
 * @api
 * @since 1.0.8.1
 */
interface UrlBasesSuggestions {

	/**
	 * Gettext source of each base: domain, text and optional context (`_x()`'s second argument).
	 *
	 * @return array<string, array{domain: string, text: string, context?: string}> Key (one of keys()) => gettext source.
	 */
	public function sources(): array;
}
