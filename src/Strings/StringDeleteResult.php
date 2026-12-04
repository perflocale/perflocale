<?php
/**
 * What StringDeletion::delete() did.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Strings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Deleted (with counts and the ids kept because they changed) or refused (nothing deleted, with the reason).
 */
final class StringDeleteResult {

	public const DELETED = 'deleted';

	public const REFUSED = 'refused';

	/**
	 * A result.
	 *
	 * @param string          $status       DELETED or REFUSED.
	 * @param int             $strings      String rows deleted.
	 * @param int             $translations Translation rows deleted.
	 * @param int             $groups       String groups deleted.
	 * @param array<int, int> $kept         Ids left because they no longer matched the request.
	 * @param string          $refusal      engine | lock_lost | list_changed | list_unreadable | check_failed | check_unreadable | rows_unreadable | rows_changed | write_failed.
	 * @param string          $message      The engine refusal's text, for the caller's report; '' otherwise.
	 */
	public function __construct(
		public readonly string $status,
		public readonly int $strings = 0,
		public readonly int $translations = 0,
		public readonly int $groups = 0,
		public readonly array $kept = [],
		public readonly string $refusal = '',
		public readonly string $message = ''
	) {
	}

	/**
	 * A refusal: nothing deleted.
	 *
	 * @param string $refusal Reason code.
	 * @param string $message Text for the caller's report.
	 * @return self
	 */
	public static function refused( string $refusal, string $message = '' ): self {
		return new self( self::REFUSED, refusal: $refusal, message: $message );
	}

	/**
	 * Whether the rows still matching were deleted (none may have matched).
	 *
	 * @return bool
	 */
	public function deleted(): bool {
		return self::DELETED === $this->status;
	}

	/**
	 * Row counts, as the GC reports them.
	 *
	 * @return array{strings: int, translations: int, groups: int}
	 */
	public function counts(): array {
		return [
			'strings'      => $this->strings,
			'translations' => $this->translations,
			'groups'       => $this->groups,
		];
	}
}
