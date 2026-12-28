<?php
/**
 * What a state record proves about a translation ({@see OwnershipProof::prove()}).
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Resync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The status, the map the engine may use, and the person marks of the live translation.
 */
final class Proof {

	/** The record proves which parts ReSync wrote. */
	public const PROVEN = 'proven';

	/** Nothing proves it: every present part is a person's. */
	public const UNKNOWN = 'unknown';

	/** The history read failed: nothing may be decided or written. */
	public const FAILED = 'failed';

	/**
	 * Constructor.
	 *
	 * @param string                                                      $status One of the constants.
	 * @param array<mixed>                                                $map    PROVEN: the sealed entries (seal removed); else none.
	 * @param list<list<string>>                                          $marks  The person marks of the live translation ({@see PersonBlocks::carry()}).
	 * @param array{title: string, content: string, excerpt: string}|null $doc    The document the map describes; null when unknown.
	 * @param bool                                                        $unread Whether a cut history walk left the document unknown.
	 * @param bool                                                        $same   Whether the live translation is that document.
	 * @param bool                                                        $sticky Whether text outside blocks may hold a person's text.
	 * @param bool                                                        $written Whether the record carries the writer seal ({@see OwnershipProof::seal()}).
	 */
	public function __construct(
		public readonly string $status,
		public readonly array $map,
		public readonly array $marks,
		public readonly ?array $doc,
		public readonly bool $unread,
		public readonly bool $same,
		public readonly bool $sticky,
		public readonly bool $written = false
	) {}

	/**
	 * Whether the live translation is, byte for byte, the text a machine write recorded, with no person's part in it.
	 *
	 * @return bool
	 */
	public function grants(): bool {
		if ( self::PROVEN !== $this->status || ! $this->written || ! $this->same || $this->sticky ) {
			return false;
		}

		foreach ( $this->marks as $mark ) {
			if ( PersonBlocks::MARK === ( $mark[0] ?? '' ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The block map the engine judges ownership by: the sealed entries of a proven record on its own base, else none.
	 *
	 * @param bool $rebased Whether the run's base is not the state's (a revision): the entries name another base.
	 * @return array<mixed>
	 */
	public function engine_map( bool $rebased = false ): array {
		return self::PROVEN === $this->status && ! $rebased ? $this->map : [];
	}

	/**
	 * The engine's person inputs: blocks re-judged and the automatic write's own parts (rebased only), sticky, marks.
	 *
	 * @param bool $rebased Whether the run's base is not the state's.
	 * @return array{bool, array<string, int>|null, bool, list<list<string>>}
	 */
	public function for_engine( bool $rebased = false ): array {
		if ( self::PROVEN !== $this->status ) {
			return [ true, null, true, $this->marks ];
		}

		$automatic = null;

		if ( $rebased ) {
			$automatic = PersonBlocks::recorded_owns( $this->map ) ?? ( null === $this->doc ? null : PersonBlocks::owns( $this->doc['content'] ) );
		}

		// The proof's marks already name each part that differs from the recorded document.
		return [ $rebased, $automatic, $this->sticky, $this->marks ];
	}
}
