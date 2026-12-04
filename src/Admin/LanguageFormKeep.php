<?php
/**
 * The typed fields of a refused Languages form submit, kept for the next view of that form.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A read-once transient per user and refused save (UserNotice's record id), checked against the blog and the form (add,
 * or edit of one language): two refused forms never share a record, and nothing comes from the URL.
 *
 * @since 1.0.8.1
 */
final class LanguageFormKeep {

	/**
	 * The form fields kept.
	 */
	public const FIELDS = [ 'slug', 'locale', 'name', 'native_name', 'flag', 'text_direction', 'date_format', 'time_format', 'is_active', 'is_default', 'perflocale_rename' ];

	/**
	 * Transient prefix, `perflocale_lang_form_{user}_{md5}` in DataRegistry.
	 */
	private const PREFIX = 'perflocale_lang_form_';

	/**
	 * Longest value kept, in characters.
	 */
	private const MAX = 200;

	/**
	 * Keep the typed fields of one form for the current user on this site.
	 *
	 * @param string               $action  'add' or 'edit'.
	 * @param int                  $lang_id Language being edited (0 on add).
	 * @param array<string, mixed> $fields  Sanitized typed values by field.
	 * @return bool
	 */
	public static function keep( string $action, int $lang_id, array $fields ): bool {
		$user  = get_current_user_id();
		$token = UserNotice::token();

		if ( $user <= 0 || '' === $token ) {
			return false;
		}

		$kept = [];

		foreach ( self::FIELDS as $field ) {
			$kept[ $field ] = is_string( $fields[ $field ] ?? null ) ? mb_substr( $fields[ $field ], 0, self::MAX ) : '';
		}

		return set_transient(
			self::PREFIX . $user . '_' . $token,
			[
				'blog'   => get_current_blog_id(),
				'form'   => $action . ':' . $lang_id,
				'fields' => $kept,
			],
			10 * MINUTE_IN_SECONDS
		);
	}

	/**
	 * The kept fields of this form, deleted as they are read; null without the UserNotice flag or a matching record.
	 *
	 * @param string $action  'add' or 'edit'.
	 * @param int    $lang_id Language being edited (0 on add).
	 * @return array<string, string>|null
	 */
	public static function take( string $action, int $lang_id ): ?array {
		$token = UserNotice::landed();

		if ( '' === $token ) {
			return null;
		}

		$user = get_current_user_id();

		if ( $user <= 0 ) {
			return null;
		}

		$record = get_transient( self::PREFIX . $user . '_' . $token );

		if ( ! is_array( $record ) || get_current_blog_id() !== ( $record['blog'] ?? null ) || $action . ':' . $lang_id !== ( $record['form'] ?? null ) || ! is_array( $record['fields'] ?? null ) ) {
			return null;
		}

		delete_transient( self::PREFIX . $user . '_' . $token );

		$out = [];

		foreach ( self::FIELDS as $field ) {
			$out[ $field ] = is_string( $record['fields'][ $field ] ?? null ) ? $record['fields'][ $field ] : '';
		}

		return $out;
	}
}
