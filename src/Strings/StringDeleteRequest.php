<?php
/**
 * What StringDeletion::delete() deletes and under which proof.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Strings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The rows as the caller read them and every predicate that made them eligible; the helper re-reads them all.
 */
final class StringDeleteRequest {

	/**
	 * A request.
	 *
	 * @param array<int, array{id: int, group_id: int, original_hash: string}> $rows            Rows as read.
	 * @param int|null                                                         $unseen_days     GC: only rows unseen longer than this many days.
	 * @param string|null                                                      $seen_by         Only rows not seen after this database time (`Y-m-d H:i:s`).
	 * @param array{bytes: string, domains: array<int, string>}|null           $protection      GC: the protected-domains row as read under Domains::GC_LOCK, and every protected domain.
	 * @param array<int, string>                                               $manual_contexts Contexts never deleted.
	 * @param array{0: string, 1: string}|null                                 $lock            Lock::row() of the lock the proof depends on.
	 * @param array<int, \Closure(string): ?bool>                              $checks          Caller checks run in the transaction, given its ' AND <marker>' condition ('' none): true goes on; false or null (unreadable) refuses.
	 * @param string|null                                                      $nested_guard    Null: an own transaction; else inside the caller's, writes carrying this ConnectionGuard condition ('' none).
	 * @param bool                                                             $untranslated    Only rows holding no translation.
	 * @param bool                                                             $unlinked        Only rows whose group holds no link.
	 * @param bool                                                             $object_links    Also delete the string links naming a deleted row.
	 * @param array<int, string>|null                                          $sources         GC: only rows whose PHP file lies in one of these scanned sources (StringDeletion::source_predicate()).
	 * @param array<int, string>|null                                          $excluded        GC: folders the scan skipped; their rows are kept. Null with sources deletes nothing.
	 */
	public function __construct(
		public readonly array $rows,
		public readonly ?int $unseen_days = null,
		public readonly ?string $seen_by = null,
		public readonly ?array $protection = null,
		public readonly array $manual_contexts = [],
		public readonly ?array $lock = null,
		public readonly array $checks = [],
		public readonly ?string $nested_guard = null,
		public readonly bool $untranslated = false,
		public readonly bool $unlinked = false,
		public readonly bool $object_links = false,
		public readonly ?array $sources = null,
		public readonly ?array $excluded = null
	) {
	}
}
