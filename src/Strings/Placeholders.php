<?php
/**
 * The placeholder check of string translations: the Strings chips, the write paths' refusal and the serve guard.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Strings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Which stored translations would make the caller's sprintf(), vsprintf() or wp_sprintf() throw on a visitor's page.
 *
 * The formatters judge (FormatTrial); this class adds only what a string cannot say: which formatter, how many
 * arguments, prose. Cold: loaded by the Strings screen, imports, jobs and CLI, and by the serving paths only for a value
 * with a `%` (not in the classmap).
 *
 * @since 1.0.8.2
 * @internal
 */
final class Placeholders {

	/**
	 * One token as PHP 8 reads it, for the editor's chips only: 1 argnum, 2 flags, 3/4 `*` width and its argnum, 5 width,
	 * 6/7 `*` precision and its argnum, 8 precision, 9 conversion. A `'` pad is never `%`, so the scan is linear.
	 */
	public const TOKEN = '%(?:%|(?:(\d+)\$)?([-+ 0]*(?:\'[^%][-+ 0]*)*)(?:(\*)(?:(\d+)\$)?|([1-9]\d*))?(?:\.(?:(\*)(?:(\d+)\$)?|(\d*)))?l?([bcdeEfFgGhHosuxX%]))';

	/** Original shapes kept per request; past this the memo starts over. */
	private const MEMO = 500;

	/** ASCII letters, read with strspn(): the plugin does not require ext-ctype. */
	private const LETTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

	/**
	 * Per-request shapes: "plural flag|original" => shape, or null for "not a format".
	 *
	 * @var array<string, array{need: int|null, stars: array<int, bool>, wp: array{lists: array<string, true>, tag: bool}|null, class: string}|null>
	 */
	private static array $shapes = [];

	/**
	 * Distinct placeholders of a text in order of first occurrence, without `%%` (the editor's chips).
	 *
	 * @param string $text Original or translation.
	 * @return array<int, string>
	 */
	public static function extract( string $text ): array {
		$out = [];
		$at  = strpos( $text, '%' );

		while ( false !== $at ) {
			if ( 1 === preg_match( '/\G' . self::TOKEN . '/', $text, $m, 0, $at ) ) {
				if ( '%%' !== $m[0] ) {
					$out[ $m[0] ] = true;
				}

				$at = strpos( $text, '%', $at + strlen( $m[0] ) );
				continue;
			}

			$at = strpos( $text, '%', $at + 1 );
		}

		return array_keys( $out );
	}

	/**
	 * Why storing $form for $original would make the caller's formatter throw, or '' when it would not.
	 *
	 * Only what throws is refused (a missing or retyped placeholder never does); an empty form always passes.
	 *
	 * @param string $original    The row's original (singular row for form 0, plural row for forms 1..N).
	 * @param string $form        The value about to be stored.
	 * @param int    $language_id Target language, for the filter.
	 * @param bool   $plural      Whether the row is one of an _n()/_nx() pair (its forms may print the count).
	 * @return string '', 'invalid', 'extra', 'width', 'star' or a reason the filter added.
	 */
	public static function refusal( string $original, string $form, int $language_id = 0, bool $plural = false ): string {
		$why = self::verdict( $original, $form, $plural );

		if ( '' !== $why ) {
			return $why;
		}

		/**
		 * Filter a translation the placeholder check accepted, before a write path stores it. Return a non-empty string to
		 * refuse it (the reason shown); any other type is reported and ignored. A filter cannot accept what the check refused.
		 *
		 * @hook  perflocale/strings/placeholder_refusal
		 * @since 1.0.8.2
		 *
		 * @param string $reason      '' (accepted).
		 * @param string $original    The row's original.
		 * @param string $form        The value about to be stored.
		 * @param int    $language_id Target language ID.
		 * @return string
		 */
		$filtered = apply_filters( 'perflocale/strings/placeholder_refusal', '', $original, $form, $language_id );

		return self::filtered_reason( $filtered );
	}

	/**
	 * The filter's result as a reason: a string as returned; anything else reported once and ignored ('').
	 *
	 * @param mixed $returned What the callbacks returned.
	 * @return string
	 */
	private static function filtered_reason( mixed $returned ): string {
		return is_string( $returned ) ? $returned : \PerfLocale\Util\FilterReturn::rejected( 'perflocale/strings/placeholder_refusal', $returned, '' );
	}

	/**
	 * The first refusal() among the non-empty forms of one row, or ''.
	 *
	 * @param string        $original    The row's original.
	 * @param array<string> $forms       Every form the row will store.
	 * @param int           $language_id Target language.
	 * @param bool          $plural      Whether the row is one of an _n()/_nx() pair.
	 * @return string
	 */
	public static function refusal_forms( string $original, array $forms, int $language_id = 0, bool $plural = false ): string {
		return self::refused_form( $original, $forms, $language_id, $plural )[0];
	}

	/**
	 * The first refused non-empty form of one row with its reason, or [ '', '' ].
	 *
	 * @param string        $original    The row's original.
	 * @param array<string> $forms       Every form the row will store.
	 * @param int           $language_id Target language.
	 * @param bool          $plural      Whether the row is one of an _n()/_nx() pair.
	 * @return array{0: string, 1: string} [ reason, form ].
	 */
	public static function refused_form( string $original, array $forms, int $language_id = 0, bool $plural = false ): array {
		foreach ( $forms as $form ) {
			$why = '' === $form ? '' : self::refusal( $original, $form, $language_id, $plural );

			if ( '' !== $why ) {
				return [ $why, $form ];
			}
		}

		return [ '', '' ];
	}

	/**
	 * refusal_forms() for a string row: a lookup-only domain is never checked (its values print through option
	 * filters, never a formatter); a row of an _n()/_nx() pair may print the count.
	 *
	 * @param string        $domain      Row domain.
	 * @param string        $context     Row context.
	 * @param string        $original    Row original.
	 * @param array<string> $forms       Every form the row will store.
	 * @param int           $language_id Target language.
	 * @param int           $string_id   Row id, to find an _nx() singular's plural row (0: none stored).
	 * @param bool          $pair        Whether the caller knows the row is one of a pair (a PO or import plural entry).
	 * @return string
	 */
	public static function row_refusal( string $domain, string $context, string $original, array $forms, int $language_id = 0, int $string_id = 0, bool $pair = false ): string {
		return self::row_verdict( $domain, $context, $original, $forms, $language_id, $string_id, $pair )[0];
	}

	/**
	 * The row_refusal() reason with whether the row was judged as one of a pair, for message().
	 *
	 * @param string        $domain      Row domain.
	 * @param string        $context     Row context.
	 * @param string        $original    Row original.
	 * @param array<string> $forms       Every form the row will store.
	 * @param int           $language_id Target language.
	 * @param int           $string_id   Row id, to find an _nx() singular's plural row (0: none stored).
	 * @param bool          $pair        Whether the caller knows the row is one of a pair.
	 * @return array{0: string, 1: bool} [ reason, plural ].
	 */
	public static function row_verdict( string $domain, string $context, string $original, array $forms, int $language_id = 0, int $string_id = 0, bool $pair = false ): array {
		if ( StringTranslation::is_lookup_only( $domain ) ) {
			return [ '', false ];
		}

		$plural = $pair || self::plural_context( $context );

		// An _nx() singular ('<ctx>') is a pair only with its plural row, which widens and tightens a plain original's check.
		if ( ! $plural && '' !== $context && $string_id > 0 && ! str_contains( $original, '%' ) && str_contains( implode( '', $forms ), '%' ) ) {
			$sibling = self::plural_sibling( $string_id, $context );

			// A failed read: refuse what either answer would refuse.
			if ( null === $sibling ) {
				$why = self::refusal_forms( $original, $forms, $language_id, true );

				return '' !== $why ? [ $why, true ] : [ self::refusal_forms( $original, $forms, $language_id ), false ];
			}

			$plural = $sibling;
		}

		$why = self::refusal_forms( $original, $forms, $language_id, $plural );

		// An untrusted text a count would turn into a character needs proof that no _nx() call formats it.
		if ( '' === $why && ! $plural && '' !== $context && 1 === preg_match( '/% +c/', implode( "\0", $forms ) ) && self::unsafe( $original, $forms, true )
			&& ! UntrustedTranslation::trusted() && ! self::never_counted( $domain, $context, $original, $string_id ) ) {
			$why = 'extra';
		}

		return [ $why, $plural ];
	}

	/**
	 * Whether a scan stored the row and its domain has no '<context> (plural)' row; false when a read failed. A row an import
	 * made says nothing of the call that prints it.
	 *
	 * @param string $domain    Row domain.
	 * @param string $context   Its context.
	 * @param string $original  Its original.
	 * @param int    $string_id Row id (0: found by its identity).
	 * @return bool
	 */
	private static function never_counted( string $domain, string $context, string $original, int $string_id ): bool {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return false;
		}

		$table = \PerfLocale\Database\Schema::table( 'strings' );
		$row   = $string_id > 0
			? $wpdb->prepare( 'SELECT file_path FROM %i WHERE id = %d', $table, $string_id )
			: $wpdb->prepare( 'SELECT file_path FROM %i WHERE original_hash = %s', $table, StringTranslation::identity_hash( $domain, $context, $original ) );
		$found = \PerfLocale\Database\Readback::select( $wpdb, $row );

		if ( ! str_ends_with( \PerfLocale\Util\Scalar::str( $found[0]['file_path'] ?? null ), '.php' ) ) {
			return false;
		}

		$pair = $context . ' (plural)';

		// The index finds the context in any case, the CAST byte for byte.
		return [] === \PerfLocale\Database\Readback::select( $wpdb, $wpdb->prepare( 'SELECT id FROM %i WHERE domain = %s AND context = %s AND CAST( context AS BINARY ) = CAST( %s AS BINARY ) LIMIT 1', $table, $domain, $pair, $pair ) );
	}

	/**
	 * Whether a row has the '<context> (plural)' row of the same _nx() call (domain, file and line); null when the read failed.
	 *
	 * @param int    $string_id Singular row id.
	 * @param string $context   Its context.
	 * @return bool|null
	 */
	private static function plural_sibling( int $string_id, string $context ): ?bool {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		$table = \PerfLocale\Database\Schema::table( 'strings' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One indexed read (primary key, then domain_context) on a write path.
		$found = $wpdb->get_col( $wpdb->prepare( 'SELECT p.context FROM %i s INNER JOIN %i p ON p.domain = s.domain AND p.file_path = s.file_path AND p.line_number = s.line_number WHERE s.id = %d AND p.context = %s LIMIT 10', $table, $table, $string_id, $context . ' (plural)' ) );

		if ( '' !== $wpdb->last_error ) {
			return null;
		}

		// SQL compares case-insensitively: the context must match byte for byte.
		return in_array( $context . ' (plural)', \PerfLocale\Util\Scalar::strings( $found ), true );
	}

	/**
	 * Whether serving any of a row's forms for $original could make the caller's formatter throw: the built-in check
	 * without the filter, for the read paths (a row stored before the write check, or by another writer).
	 *
	 * @param string        $original The row's original.
	 * @param array<string> $forms    Every form the row serves.
	 * @param bool          $plural   Whether the row is one of an _n()/_nx() pair.
	 * @param bool          $guessed  Whether $plural is only a guess (a plain original then keeps the prose allowance).
	 * @return bool
	 */
	public static function unsafe( string $original, array $forms, bool $plural = false, bool $guessed = false ): bool {
		foreach ( $forms as $form ) {
			if ( '' !== self::verdict( $original, $form, $plural, $guessed ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * unsafe() for a served row, with no read: a lookup-only domain is never checked; any row with a context may print
	 * the count, as an _nx() singular's pair is not in hand. Only a pair marker context is sure, so only it judges a plain
	 * original as a format (an _x row a save accepted stays served); PluralRules::counted() does so when _nx() asks.
	 *
	 * @param string        $domain   Row domain.
	 * @param string        $context  Row context.
	 * @param string        $original Row original.
	 * @param array<string> $forms    Every form the row serves.
	 * @return bool
	 */
	public static function served_unsafe( string $domain, string $context, string $original, array $forms ): bool {
		return ! StringTranslation::is_lookup_only( $domain ) && self::unsafe( $original, $forms, '' !== $context, ! self::plural_context( $context ) );
	}

	/**
	 * Whether a row's context marks one of an _n()/_nx() pair: 'singular', 'plural' or '<ctx> (plural)'.
	 *
	 * The _nx() singular ('<ctx>') needs its '<ctx> (plural)' sibling, which only the caller can look up.
	 *
	 * @param string $context Row context.
	 * @return bool
	 */
	public static function plural_context( string $context ): bool {
		return 'singular' === $context || 'plural' === $context || ( strlen( $context ) > 9 && str_ends_with( $context, ' (plural)' ) );
	}

	/**
	 * The reason as the person reads it.
	 *
	 * @param string $reason   A refusal() result.
	 * @param string $original The original, to name the placeholder ('' when unknown).
	 * @param string $form     The refused form ('' when unknown).
	 * @param bool   $plural   Whether the row is one of an _n()/_nx() pair.
	 * @return string
	 */
	public static function message( string $reason, string $original = '', string $form = '', bool $plural = false ): string {
		$token = 'extra' === $reason && '' !== $form ? self::added_token( $original, $form ) : '';
		// The caller of a placeholder-free, non-plural original only echoes it, so `%%` would print as is.
		$plain = '' !== $original && ! $plural && ! str_contains( $original, '%' );

		if ( '' !== $token ) {
			return $plain
				/* translators: %s: a placeholder such as %s. */
				? sprintf( __( 'it uses the placeholder %s, which the original does not have (remove it, or write the character itself instead of the percent code)', 'perflocale' ), $token )
				/* translators: 1: a placeholder such as %s, 2: a doubled percent sign (%%). */
				: sprintf( __( 'it uses the placeholder %1$s, which the original does not have (remove it, or write a percent sign as %2$s)', 'perflocale' ), $token, '%%' );
		}

		if ( $plain && in_array( $reason, [ 'invalid', 'extra' ], true ) ) {
			return 'invalid' === $reason
				? __( 'it has a percent sign that is not a placeholder (remove it, or write the character itself instead of the percent code)', 'perflocale' )
				: __( 'it uses a placeholder the original does not have (remove it, or write the character itself instead of the percent code)', 'perflocale' );
		}

		return match ( $reason ) {
			'invalid'  => __( 'it has a percent sign that is not a placeholder (write a percent sign as %%)', 'perflocale' ),
			'extra'    => __( 'it uses a placeholder the original does not have (remove it, or write a percent sign as %%)', 'perflocale' ),
			'width'    => __( 'a placeholder width or precision is too large', 'perflocale' ),
			'star'     => __( 'a * width or precision is on another placeholder than in the original', 'perflocale' ),
			'original' => __( 'its original could not be read', 'perflocale' ),
			default    => __( 'a check on this site refused it', 'perflocale' ),
		};
	}

	/**
	 * The first chip of $form that $original lacks, or ''.
	 *
	 * @param string $original Original.
	 * @param string $form     Form.
	 * @return string
	 */
	private static function added_token( string $original, string $form ): string {
		$added = array_diff( self::extract( $form ), self::extract( $original ) );

		return [] === $added ? '' : (string) reset( $added );
	}

	/**
	 * The built-in verdict (refusal() without the filter): a form is refused when it throws in a formatter in which the
	 * original does not, with the arguments the original takes, or uses an argument as the original does not
	 * (PlaceholderUse).
	 *
	 * @param string $original Original.
	 * @param string $form     Form.
	 * @param bool   $plural   Whether the row is one of an _n()/_nx() pair.
	 * @param bool   $guessed  Whether $plural is only a guess (serve path, a context that is not a pair marker).
	 * @return string
	 */
	private static function verdict( string $original, string $form, bool $plural, bool $guessed = false ): string {
		if ( ! str_contains( $form, '%' ) ) {
			return '';
		}

		require_once __DIR__ . '/FormatTrial.php';

		$source = FormatTrial::sizes( $original );

		// No trial on an original that could allocate or run long (the form's budget too): nothing with a `%` is stored for it.
		if ( $source['long'] || $source['max'] > FormatTrial::HARD || substr_count( $original, '%' ) * max( FormatTrial::CAP, $source['max'] ) > FormatTrial::BUDGET ) {
			return 'width';
		}

		$shape = self::shape( $original, $plural );

		// Neither formatter takes the original (strftime, %tag%): as core, no check.
		if ( null === $shape ) {
			return '';
		}

		$target = FormatTrial::sizes( $form );
		$why    = self::why( $shape, $form, $target, max( FormatTrial::CAP, $source['max'] ) );

		// A known pair's caller formats every form with the count, so its plain original is a format too. Else prose in, prose
		// out: a prose or plain original refuses only a form with a real token.
		if ( '' !== $why && ( 'format' === $shape['class'] || ( 'plain' === $shape['class'] && $plural && ! $guessed ) || ( 'width' === $why && ( $target['long'] || $target['letter'] ) ) || self::sure( $form ) ) ) {
			return $why;
		}

		// An argument printed in part, as text for a number, or moved into a tag throws nothing, but makes markup kses has not seen.
		if ( ! str_contains( $form, '<' ) && 1 !== preg_match( '/%(?!%|(?:\d+\$)?[sdu])|&(?:amp;)*[#0-9A-Za-z]*%/', $form )
			&& ( 1 !== preg_match( '/%(?:\d+\$)?s/', $form ) || 1 !== preg_match( '/%(?!%|(?:\d+\$)?s)/', $original ) ) ) {
			return '';
		}

		require_once __DIR__ . '/PlaceholderUse.php';

		// A guessed pair keeps the prose allowance, as above: Save took "50 % cheaper" for such a row.
		return PlaceholderUse::differs( $original, $form, $plural && ! $guessed ) ? 'extra' : '';
	}

	/**
	 * The first reason the form throws where the original does not, or ''.
	 *
	 * @param array{need: int|null, stars: array<int, bool>, wp: array{lists: array<string, true>, tag: bool}|null, class: string} $shape  Original.
	 * @param string                                                                                                                 $form   Form.
	 * @param array{max: int, letter: bool, long: bool}                                                                              $target Form sizes.
	 * @param int                                                                                                                    $limit  Width allowed.
	 * @return string
	 */
	private static function why( array $shape, string $form, array $target, int $limit ): string {
		if ( $target['long'] || $target['max'] > $limit || substr_count( $form, '%' ) * $limit > FormatTrial::BUDGET ) {
			return $target['long'] || $target['letter'] ? 'width' : 'invalid';
		}

		$need = $shape['need'];

		if ( null !== $need ) {
			if ( FormatTrial::throws( $form, array_fill( 0, $need, 1 ) ) ) {
				return FormatTrial::throws( $form, array_fill( 0, FormatTrial::CAP, 1 ) ) ? 'invalid' : 'extra';
			}

			foreach ( FormatTrial::stars( $form, $need ) as $i => $minus ) {
				if ( ! isset( $shape['stars'][ $i ] ) || ( $shape['stars'][ $i ] && ! $minus ) ) {
					return 'star';
				}
			}
		}

		if ( null !== $shape['wp'] ) {
			$wp = FormatTrial::wp( $form );

			if ( null === $wp ) {
				return 'invalid';
			}

			if ( [] !== array_diff_key( $wp['lists'], $shape['wp']['lists'] ) ) {
				return 'extra';
			}
		}

		return '';
	}

	/**
	 * What the original takes, memoised per request: null when neither formatter takes it.
	 *
	 * @param string $original Original (its sizes already checked).
	 * @param bool   $plural   Whether the row is one of an _n()/_nx() pair.
	 * @return array{need: int|null, stars: array<int, bool>, wp: array{lists: array<string, true>, tag: bool}|null, class: string}|null
	 */
	private static function shape( string $original, bool $plural ): ?array {
		$key = ( $plural ? '1|' : '0|' ) . $original;

		if ( array_key_exists( $key, self::$shapes ) ) {
			return self::$shapes[ $key ];
		}

		if ( count( self::$shapes ) >= self::MEMO ) {
			self::$shapes = [];
		}

		if ( ! str_contains( $original, '%' ) ) {
			// A plural row's forms may print the count ("One item" -> "%d товар").
			$shape = [
				'need'  => $plural ? 1 : 0,
				'stars' => [],
				'wp'    => [
					'lists' => [],
					'tag'   => false,
				],
				'class' => 'plain',
			];
		} else {
			$need = FormatTrial::need( $original );
			$wp   = FormatTrial::wp( $original );
			// `%l` before a letter is a word tag (`%link%`), not a list.
			$wp    = null !== $wp && ! $wp['tag'] ? $wp : null;
			$shape = null === $need && null === $wp ? null : [
				'need'  => $need,
				'stars' => null === $need ? [] : FormatTrial::stars( $original, $need ),
				'wp'    => $wp,
				'class' => self::prose_only( $original ) ? 'prose' : 'format',
			];
		}

		self::$shapes[ $key ] = $shape;

		return $shape;
	}

	/**
	 * Whether every `%` of an original is prose-shaped or its last byte (none is `%%`).
	 *
	 * A last `%` is literal in wp_sprintf() and throws in vsprintf(), so it says nothing of a format ("Up to 15%").
	 *
	 * @param string $text Original.
	 * @return bool
	 */
	public static function prose_only( string $text ): bool {
		$last = strlen( $text ) - 1;
		$at   = strpos( $text, '%' );

		while ( false !== $at ) {
			if ( $at !== $last && ! self::prose_at( $text, $at ) ) {
				return false;
			}

			$at = strpos( $text, '%', $at + 1 );
		}

		return true;
	}

	/**
	 * Whether a form has a real token: a piece sprintf() reads that is not prose-shaped, or a head too large before a
	 * letter.
	 *
	 * @param string $form Form.
	 * @return bool
	 */
	private static function sure( string $form ): bool {
		$len = strlen( $form );
		$at  = strpos( $form, '%' );

		while ( false !== $at ) {
			if ( $at + 1 < $len && '%' === $form[ $at + 1 ] ) {
				$at = strpos( $form, '%', $at + 2 );
				continue;
			}

			$end   = strpos( $form, '%', $at + 1 );
			$piece = false === $end ? substr( $form, $at ) : substr( $form, $at, $end - $at );
			$sizes = FormatTrial::sizes( $piece );

			if ( $sizes['max'] > FormatTrial::CAP ? $sizes['letter'] : ( FormatTrial::token( $piece ) && ! self::prose_at( $form, $at ) ) ) {
				return true;
			}

			$at = $end;
		}

		return false;
	}

	/**
	 * Whether the `%` at $at reads as prose: spaces, an ASCII letter, then an ASCII letter, `'` or a byte >= 0x80
	 * ("50% off", "50 % de", "50 % d'un"). Bytes only, so every PHP version agrees.
	 *
	 * @param string $text Text.
	 * @param int    $at   Offset of the `%`.
	 * @return bool
	 */
	public static function prose_at( string $text, int $at ): bool {
		$spaces = strspn( $text, ' ', $at + 1 );
		$first  = $at + 1 + $spaces;

		if ( $spaces < 1 || ! isset( $text[ $first + 1 ] ) || 1 !== strspn( $text[ $first ], self::LETTERS ) ) {
			return false;
		}

		$next = $text[ $first + 1 ];

		return 1 === strspn( $next, self::LETTERS ) || "'" === $next || ord( $next ) >= 0x80;
	}
}
