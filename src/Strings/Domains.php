<?php
/**
 * String domains: the names, the sets and the per-domain capability.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Strings;

use PerfLocale\Concurrency\Lock;
use PerfLocale\Database\OptionRead;
use PerfLocale\Database\OptionWriter;
use PerfLocale\Util\Scalar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The text domains PerfLocale owns, for admin, job and add-on code.
 * A translated page view loads only the string service of its mode, never this class.
 */
final class Domains {

	/** ACF options pages, widgets and custom storage ids. */
	public const ACF_OPTIONS = StringTranslation::ACF_OPTIONS;

	/** Meta Box settings pages. */
	public const MB_SETTINGS = StringTranslation::MB_SETTINGS;

	/** ACF field settings; ACF calls __() on it. */
	public const ACF_FIELDS = StringTranslation::ACF_FIELDS;

	/** Meta Box choice and form labels. */
	public const MB_FIELDS = StringTranslation::MB_FIELDS;

	/** Post type and taxonomy labels. */
	public const LABELS = StringTranslation::LABELS;

	/** Domains served by lookup only. */
	public const LOOKUP_ONLY = StringTranslation::LOOKUP_ONLY;

	/**
	 * Domains the orphan-scope sweep may run on (scope = first context segment).
	 * Not LABELS: its first segment is a kind, so a sweep would remove every row.
	 */
	public const SWEEPABLE = [
		self::ACF_OPTIONS,
		self::MB_SETTINGS,
	];

	/**
	 * Domains kept in `perflocale_gc_protected_domains`: registered by hand, never rediscovered
	 * by the scanner, so the protection must hold while the host plugin is inactive.
	 */
	public const GC_PROTECTED = [
		self::ACF_OPTIONS,
		self::MB_SETTINGS,
		self::ACF_FIELDS,
		self::MB_FIELDS,
		self::LABELS,
	];

	/** The option listing the domains the strings GC never deletes from. */
	public const PROTECTED_OPTION = 'perflocale_gc_protected_domains';

	/** Lock::with() name the protection writers and the strings GC share. */
	public const GC_LOCK = 'strings_gc_protected';

	/** Lease of a protection write, in seconds. */
	private const PROTECT_LOCK_TTL = 30;

	/**
	 * Restricted-domain lists of this request, keyed by blog id and user id.
	 *
	 * @var array<string, array<int, string>>
	 */
	private static array $restricted = [];

	/**
	 * Whether a domain is served by lookup only.
	 *
	 * @param string $domain Text domain.
	 * @return bool
	 */
	public static function is_lookup_only( string $domain ): bool {
		return StringTranslation::is_lookup_only( $domain );
	}

	/**
	 * Whether the gettext filters attach for a loaded map.
	 *
	 * @param bool $gettext_rows Whether the map holds a row of a gettext domain.
	 * @param bool $any_rows     Whether the map holds any row.
	 * @return bool
	 */
	public static function should_attach_gettext( bool $gettext_rows, bool $any_rows ): bool {
		return StringTranslation::should_attach_gettext( $gettext_rows, $any_rows );
	}

	/**
	 * The domains the current user may not see, resolved once per request and user.
	 *
	 * @return array<int, string>
	 */
	public static function restricted_for_current_user(): array {
		// Nothing restricts a domain until a site names a capability: no user lookups then.
		if ( ! has_filter( 'perflocale/strings/domain_capability' ) ) {
			return [];
		}

		$key = get_current_blog_id() . ':' . get_current_user_id();

		if ( isset( self::$restricted[ $key ] ) ) {
			return self::$restricted[ $key ];
		}

		/**
		 * The capability a user needs to list, save, export, import or translate a domain's strings.
		 *
		 * An unnamed domain is visible to everyone the entry point admits. Keys match the domain byte for byte.
		 *
		 * @hook perflocale/strings/domain_capability
		 * @since 1.0.8
		 * @param array<string, mixed> $map Text domain => capability.
		 */
		$map  = apply_filters( 'perflocale/strings/domain_capability', self::no_capabilities() );
		$deny = [];

		foreach ( (array) $map as $domain => $capability ) {
			$domain = Scalar::str( $domain );

			if ( '' === $domain || ! is_string( $capability ) || '' === $capability ) {
				continue;
			}

			if ( ! current_user_can( $capability ) ) {
				$deny[] = $domain;
			}
		}

		self::$restricted[ $key ] = $deny;

		return $deny;
	}

	/**
	 * Default of `perflocale/strings/domain_capability`: none.
	 *
	 * @return array<string, mixed>
	 */
	private static function no_capabilities(): array {
		return [];
	}

	/**
	 * Whether the current user may not see a domain.
	 *
	 * @param string $domain Text domain.
	 * @return bool
	 */
	public static function is_restricted( string $domain ): bool {
		return in_array( $domain, self::restricted_for_current_user(), true );
	}

	/**
	 * Drop the per-request memo (user switch inside a request, tests).
	 *
	 * @return void
	 */
	public static function reset_memo(): void {
		self::$restricted = [];
	}

	/**
	 * The label the Strings page shows for a domain.
	 *
	 * @param string $domain Text domain.
	 * @return string
	 */
	public static function label( string $domain ): string {
		$label = self::LABELS === $domain ? __( 'Post type and taxonomy labels', 'perflocale' ) : $domain;

		/**
		 * A label for a text domain on the Strings page.
		 *
		 * @hook perflocale/strings/domain_label
		 * @since 1.0.8
		 * @param string $label  The label (the raw domain by default).
		 * @param string $domain The text domain.
		 */
		$filtered = Scalar::str( apply_filters( 'perflocale/strings/domain_label', $label, $domain ) );

		return '' !== $filtered ? $filtered : $domain;
	}

	/**
	 * Add GC_PROTECTED to the stored protected-domains option; idempotent.
	 *
	 * @return bool Whether the row holds every GC_PROTECTED domain.
	 */
	public static function ensure_site_options(): bool {
		return self::protect( self::GC_PROTECTED );
	}

	/**
	 * Add domains to the stored protected-domains option; never removes one (the strings GC skips what it lists).
	 *
	 * Under GC_LOCK (busy: false), compare-and-set on the bytes read, up to three tries; a failed or unreadable read
	 * writes nothing.
	 *
	 * @param string[] $domains Domains to add.
	 * @return bool Whether the row holds every domain.
	 */
	public static function protect( array $domains ): bool {
		$add = array_values( array_filter( Scalar::strings( $domains ), static fn( string $d ): bool => '' !== $d ) );

		return true === Lock::with( self::GC_LOCK, self::PROTECT_LOCK_TTL, static fn(): bool => self::add_protected( $add ) );
	}

	/**
	 * The compare-and-set loop of protect(), under its lock; true only when a read-back holds the prior and new domains.
	 *
	 * @param list<string> $add Domains to add.
	 * @return bool
	 */
	private static function add_protected( array $add ): bool {
		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			$row     = OptionRead::of( self::PROTECTED_OPTION );
			$current = self::decode_protected( $row );

			if ( null === $current ) {
				return false;
			}

			$merged = array_values( array_unique( array_merge( $current, $add ) ) );

			if ( $merged === $current ) {
				return true;
			}

			$old     = null === $row->bytes ? false : maybe_unserialize( $row->bytes );
			$written = OptionWriter::compare_and_set( self::PROTECTED_OPTION, $merged, $old, $row->bytes, false, true );

			// Null: the row changed since the read (or the write failed), so read again.
			if ( null === $written ) {
				continue;
			}

			// A written row proves nothing by itself (a pre_update_option filter may rewrite it): read it back.
			$now = $written ? self::decode_protected( OptionRead::of( self::PROTECTED_OPTION ) ) : null;

			return null !== $now && [] === array_diff( $merged, $now );
		}

		return false;
	}

	/**
	 * The stored protected domains, read past every cache; null when the read failed or the row is unreadable.
	 *
	 * @return list<string>|null
	 */
	public static function stored_protected(): ?array {
		return self::decode_protected( OptionRead::of( self::PROTECTED_OPTION ) );
	}

	/**
	 * The domains a read row lists: [] for no row; null for a failed read or anything but a serialized array of strings.
	 *
	 * @param OptionRead $row The read.
	 * @return list<string>|null
	 */
	public static function decode_protected( OptionRead $row ): ?array {
		if ( $row->failed ) {
			return null;
		}

		if ( null === $row->bytes ) {
			return [];
		}

		// Truncated bytes come back from maybe_unserialize() as the raw string: corrupt, never a one-domain list.
		$value = maybe_unserialize( $row->bytes );

		if ( ! is_array( $value ) ) {
			return null;
		}

		$domains = [];

		foreach ( $value as $domain ) {
			if ( ! is_string( $domain ) ) {
				return null;
			}

			if ( '' !== $domain ) {
				$domains[] = $domain;
			}
		}

		return $domains;
	}
}
