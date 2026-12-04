<?php
/**
 * Country lookups in a MaxMind DB (.mmdb) file.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

namespace PerfLocale\Router\Geo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the search tree and one field path per lookup from a MaxMind DB v2 file (maxmind.github.io/MaxMind-DB/).
 * Every read is bounded by the file and a step budget; nothing throws, and no IP or path reaches a message.
 *
 * @since 1.0.8.1
 */
final class MmdbReader {

	private const MARKER = "\xAB\xCD\xEFMaxMind.com";

	/** The metadata starts in the last 128 KiB (spec). */
	private const META_WINDOW = 131072;

	private const PAGE = 4096;

	/** Pages kept per reader: 256 KiB at most. */
	private const MAX_PAGES = 64;

	/** Control bytes decoded per lookup; a real record needs a few hundred. */
	private const MAX_STEPS = 20000;

	private const MAX_DEPTH = 512;

	/** Added to a pointer's value, by pointer length in bytes (spec). */
	private const POINTER_BIAS = [
		1 => 0,
		2 => 2048,
		3 => 526336,
		4 => 0,
	];

	/** Added to the extra size bytes, by the control byte's size field. */
	private const SIZE_BIAS = [
		29 => 29,
		30 => 285,
		31 => 65821,
	];

	/** Payload bytes of the fixed-size types, by type number; 0: any length up to the file. */
	private const SCALAR_MAX = [
		2  => 0,
		3  => 8,
		4  => 0,
		5  => 2,
		6  => 4,
		8  => 4,
		9  => 8,
		10 => 16,
		15 => 4,
	];

	/**
	 * @var resource
	 */
	private $fh;

	private int $size = 0;

	/** End of the readable region: the file while the metadata is read, then the metadata marker. */
	private int $end = 0;

	private int $node_count = 0;

	private int $record_size = 0;

	private int $node_bytes = 0;

	private int $tree_size = 0;

	private int $data_start = 0;

	private int $ip_version = 0;

	private string $type = '';

	private int $epoch = 0;

	private ?int $v4_start = null;

	/**
	 * @var array<int, string>
	 */
	private array $pages = [];

	private int $steps = 0;

	/**
	 * @param resource $fh Open handle.
	 */
	private function __construct( $fh ) {
		$this->fh = $fh;
	}

	/**
	 * Close the file.
	 */
	public function __destruct() {
		fclose( $this->fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Paired with open().
	}

	/**
	 * Open a checked real path; null when it cannot be read, changed after the check, or is no valid MaxMind DB v2 file.
	 *
	 * @param string $real_path Resolved path (realpath()).
	 * @return self|null
	 */
	public static function open( string $real_path ): ?self {
		if ( PHP_INT_SIZE < 8 ) {
			return null;
		}

		// 'n' = O_NONBLOCK: a FIFO swapped in after the path check cannot block the open; init() refuses it.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Random-access read; WP_Filesystem has none. @: null reports the failure.
		$fh = @fopen( $real_path, 'rbn' );

		if ( false === $fh ) {
			return null;
		}

		// Exact reads: the page cache below replaces PHP's 8 KiB read-ahead.
		stream_set_read_buffer( $fh, 0 );
		$reader = new self( $fh );

		return $reader->init( $real_path ) ? $reader : null;
	}

	/**
	 * The file's metadata.
	 *
	 * @return array{type: string, epoch: int, ip_version: int}
	 */
	public function metadata(): array {
		return [
			'type'       => $this->type,
			'epoch'      => $this->epoch,
			'ip_version' => $this->ip_version,
		];
	}

	/**
	 * Default field path of the country code for a database type: GeoIP2 and DB-IP, IPinfo location; [] for others.
	 *
	 * @param string $type The metadata's database_type.
	 * @return list<string>
	 */
	public static function country_path( string $type ): array {
		if ( str_contains( $type, 'Country' ) || str_contains( $type, 'City' ) || 'GeoIP2-Enterprise' === $type ) {
			return [ 'country', 'iso_code' ];
		}

		return str_starts_with( $type, 'ipinfo ' ) && str_contains( $type, 'location' ) ? [ 'country_code' ] : [];
	}

	/**
	 * Country code at $path in the record for $ip: two letters, '' when there is none, null on a file error.
	 *
	 * @param string       $ip   IPv4 or IPv6 address.
	 * @param list<string> $path Map keys from the record to the code.
	 * @return string|null
	 */
	public function country( string $ip, array $path ): ?string {
		$this->steps = 0;
		$packed      = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- false on invalid input, checked below.

		if ( ! is_string( $packed ) || ( 16 === strlen( $packed ) && 4 === $this->ip_version ) ) {
			return '';
		}

		$bits = strlen( $packed ) * 8;
		$node = 32 === $bits ? $this->v4_start() : 0;

		for ( $i = 0; null !== $node && $i < $bits && $node < $this->node_count; $i++ ) {
			$node = $this->node( $node, ( ord( $packed[ $i >> 3 ] ) >> ( 7 - ( $i & 7 ) ) ) & 1 );
		}

		if ( null === $node || $node < $this->node_count ) {
			return null;
		}

		return $node === $this->node_count ? '' : $this->value( $node, $path );
	}

	/**
	 * Whether one of the first records from the IPv4 start (then node 0) holds a code at $path; null on a file error.
	 *
	 * @param list<string> $path Map keys from the record to the code.
	 * @return bool|null
	 */
	public function has_codes( array $path ): ?bool {
		$start = $this->v4_start();

		if ( null === $start ) {
			return null;
		}

		$stack   = array_values( array_unique( [ 0, $start ] ) );
		$nodes   = 0;
		$tested  = [];
		$records = 0;

		while ( [] !== $stack && $nodes < 4096 && $records < 32 ) {
			$node = (int) array_pop( $stack );

			if ( $node > $this->node_count && ! isset( $tested[ $node ] ) ) {
				$tested[ $node ] = true;
				$this->steps     = 0;
				++$records;
				$code            = $this->value( $node, $path );

				if ( null === $code || '' !== $code ) {
					return null === $code ? null : true;
				}
			} elseif ( $node < $this->node_count ) {
				++$nodes;
				$right = $this->node( $node, 1 );
				$left  = $this->node( $node, 0 );

				if ( null === $right || null === $left ) {
					return null;
				}

				array_push( $stack, $right, $left );
			}
		}

		return false;
	}

	/**
	 * Check the handle against the path, then read and check the metadata.
	 *
	 * @param string $real_path Path just opened.
	 * @return bool
	 */
	private function init( string $real_path ): bool {
		$fstat = fstat( $this->fh );
		$stat  = @stat( $real_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- false when the file went away.

		// Only the regular file the path check saw: anything swapped in between is refused.
		if ( ! is_array( $fstat ) || ! is_array( $stat ) || 0100000 !== ( $fstat['mode'] & 0170000 ) || $fstat['dev'] !== $stat['dev'] || $fstat['ino'] !== $stat['ino'] ) {
			return false;
		}

		$this->size = (int) $fstat['size'];
		$this->end  = $this->size;
		$at         = false;

		// The last 4 KiB hold the metadata of every known file; else the whole window the spec allows.
		foreach ( [ 4096, self::META_WINDOW ] as $want ) {
			$window = min( $this->size, $want );

			if ( $window < 64 || 0 !== fseek( $this->fh, $this->size - $window ) ) {
				return false;
			}

			$tail = fread( $this->fh, $window ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Random-access read.
			$at   = is_string( $tail ) && strlen( $tail ) === $window ? strrpos( $tail, self::MARKER ) : false;

			if ( false !== $at || $window === $this->size ) {
				break;
			}
		}

		if ( false === $at ) {
			return false;
		}

		$marker = $this->size - $window + $at;
		$meta   = $this->metadata_fields( $marker + strlen( self::MARKER ) );

		// node_count is a uint32 in the spec: a larger one would overflow the tree size into a float.
		if ( null === $meta || 2 !== $meta['binary_format_major_version'] || ! in_array( $meta['record_size'], [ 24, 28, 32 ], true )
			|| ! in_array( $meta['ip_version'], [ 4, 6 ], true ) || $meta['node_count'] < 1 || $meta['node_count'] > 0xFFFFFFFF
			|| '' === $meta['database_type']
		) {
			return false;
		}

		$this->node_count  = $meta['node_count'];
		$this->record_size = $meta['record_size'];
		$this->node_bytes  = intdiv( $this->record_size, 4 );
		$this->tree_size   = $this->node_count * $this->node_bytes;
		$this->data_start  = $this->tree_size + 16;
		$this->ip_version  = $meta['ip_version'];
		$this->type        = $meta['database_type'];
		$this->epoch       = $meta['build_epoch'];
		$this->end         = $marker;
		$this->pages       = [];

		return $this->data_start <= $marker;
	}

	/**
	 * The metadata keys this reader uses; null when one is missing or of the wrong type.
	 *
	 * @param int $meta Offset of the metadata map (also its pointer base).
	 * @return array{node_count: int, record_size: int, ip_version: int, binary_format_major_version: int, build_epoch: int, database_type: string}|null
	 */
	private function metadata_fields( int $meta ): ?array {
		$want = [
			'node_count'                  => 0,
			'record_size'                 => 0,
			'ip_version'                  => 0,
			'binary_format_major_version' => 0,
			'build_epoch'                 => 0,
			'database_type'               => '',
		];
		$got  = [];
		$head = $this->head( $meta, $meta );

		if ( null === $head || 7 !== $head[0] ) {
			return null;
		}

		$at = $head[2];

		for ( $i = 0; $i < $head[1]; $i++ ) {
			$key = $this->key_at( $at, $meta );
			$at  = null === $key ? null : $this->skip( $at, $meta, 0 );
			$val = null !== $key && null !== $at && isset( $want[ $key ] ) ? $this->scalar( $at, $meta, is_string( $want[ $key ] ) ) : false;
			$at  = null === $at || null === $val ? null : $this->skip( $at, $meta, 0 );

			if ( null === $at ) {
				return null;
			}

			if ( false !== $val ) {
				$got[ (string) $key ] = $val;
			}
		}

		foreach ( $want as $key => $default ) {
			if ( ! isset( $got[ $key ] ) || gettype( $got[ $key ] ) !== gettype( $default ) ) {
				return null;
			}
		}

		/** @var array{node_count: int, record_size: int, ip_version: int, binary_format_major_version: int, build_epoch: int, database_type: string} $got */
		return $got;
	}

	/**
	 * Start node for an IPv4 address: node 0 in an IPv4 tree, else the node after 96 zero bits.
	 *
	 * @return int|null
	 */
	private function v4_start(): ?int {
		if ( 4 === $this->ip_version ) {
			return 0;
		}

		if ( null === $this->v4_start ) {
			$node = 0;

			for ( $i = 0; $i < 96 && null !== $node && $node < $this->node_count; $i++ ) {
				$node = $this->node( $node, 0 );
			}

			$this->v4_start = $node;
		}

		return $this->v4_start;
	}

	/**
	 * One record of a search tree node.
	 *
	 * @param int $node Node number.
	 * @param int $bit  0 left, 1 right.
	 * @return int|null
	 */
	private function node( int $node, int $bit ): ?int {
		$len = $this->node_bytes;
		$off = $node * $len;
		$at  = $off % self::PAGE;
		$raw = isset( $this->pages[ intdiv( $off, self::PAGE ) ] ) && $at + $len <= self::PAGE
			? substr( $this->pages[ intdiv( $off, self::PAGE ) ], $at, $len )
			: $this->bytes( $off, $len );

		if ( null === $raw || strlen( $raw ) !== $len ) {
			return null;
		}

		if ( 24 === $this->record_size ) {
			$i = 3 * $bit;

			return ( ord( $raw[ $i ] ) << 16 ) | ( ord( $raw[ $i + 1 ] ) << 8 ) | ord( $raw[ $i + 2 ] );
		}

		if ( 28 === $this->record_size ) {
			$i = 0 === $bit ? 0 : 4;

			return ( ( 0 === $bit ? ord( $raw[3] ) >> 4 : ord( $raw[3] ) & 0x0F ) << 24 ) | ( ord( $raw[ $i ] ) << 16 ) | ( ord( $raw[ $i + 1 ] ) << 8 ) | ord( $raw[ $i + 2 ] );
		}

		return self::uint( substr( $raw, 4 * $bit, 4 ) );
	}

	/**
	 * The code at $path in the record a tree leaf points to.
	 *
	 * @param int          $leaf Record value above node_count.
	 * @param list<string> $path Map keys.
	 * @return string|null
	 */
	private function value( int $leaf, array $path ): ?string {
		$off = $leaf - $this->node_count + $this->tree_size;

		// A leaf pointing into the tree or the separator is corrupt.
		if ( $off < $this->data_start ) {
			return null;
		}

		foreach ( $path as $key ) {
			$off = $this->find( $off, $key );

			if ( null === $off || $off < 0 ) {
				return null === $off ? null : '';
			}
		}

		$head = $this->resolve( $off, $this->data_start );

		if ( null === $head || 2 !== $head[0] || 2 !== $head[1] ) {
			return null === $head ? null : '';
		}

		$code = $this->bytes( $head[2], 2 );

		if ( null === $code ) {
			return null;
		}

		return 1 === preg_match( '/\A[A-Za-z]{2}\z/', $code ) ? strtoupper( $code ) : '';
	}

	/**
	 * Offset of $key's value in the map at $off (one pointer followed); -1 when absent or not a map, null on an error.
	 *
	 * @param int    $off Value offset.
	 * @param string $key Map key.
	 * @return int|null
	 */
	private function find( int $off, string $key ): ?int {
		$base = $this->data_start;
		$head = $this->resolve( $off, $base );

		if ( null === $head || 7 !== $head[0] ) {
			return null === $head ? null : -1;
		}

		$at = $head[2];

		for ( $i = 0; $i < $head[1]; $i++ ) {
			$name = $this->key_at( $at, $base );
			$at   = null === $name ? null : $this->skip( $at, $base, 0 );

			if ( null === $at || $name === $key ) {
				return $at;
			}

			$at = $this->skip( $at, $base, 0 );

			if ( null === $at ) {
				return null;
			}
		}

		return -1;
	}

	/**
	 * A map key: its text up to 64 bytes ('' when longer), null when it is no string.
	 *
	 * @param int $off  Key offset.
	 * @param int $base Pointer base.
	 * @return string|null
	 */
	private function key_at( int $off, int $base ): ?string {
		$head = $this->resolve( $off, $base );

		if ( null === $head || 2 !== $head[0] ) {
			return null;
		}

		return $head[1] > 64 ? '' : $this->bytes( $head[2], $head[1] );
	}

	/**
	 * A metadata value: a string up to 256 bytes, or an unsigned integer up to PHP_INT_MAX; null on anything else.
	 *
	 * @param int  $off    Value offset.
	 * @param int  $base   Pointer base.
	 * @param bool $text Whether a string is expected.
	 * @return string|int|null
	 */
	private function scalar( int $off, int $base, bool $text ): string|int|null {
		$head = $this->resolve( $off, $base );

		// Widths checked before the read: uint16 2 bytes, uint32 4, uint64 8 at most; strings 256.
		if ( null === $head || ( $text ? 2 !== $head[0] || $head[1] > 256 : ! in_array( $head[0], [ 5, 6, 9 ], true ) || $head[1] > self::SCALAR_MAX[ $head[0] ] ) ) {
			return null;
		}

		$raw = $this->bytes( $head[2], $head[1] );

		if ( $text || null === $raw ) {
			return $raw;
		}

		if ( 8 === strlen( $raw ) && ord( $raw[0] ) > 0x7F ) {
			return null;
		}

		return self::uint( $raw );
	}

	/**
	 * The head of the value at $off, following one pointer; a pointer to a pointer is an error.
	 *
	 * @param int $off  Value offset.
	 * @param int $base Pointer base.
	 * @return array{0: int, 1: int, 2: int}|null
	 */
	private function resolve( int $off, int $base ): ?array {
		$head = $this->head( $off, $base );

		if ( null !== $head && 1 === $head[0] ) {
			$head = $this->head( $head[1], $base );
		}

		return null === $head || 1 === $head[0] ? null : $head;
	}

	/**
	 * Offset after the value at $off; a pointer is not followed.
	 *
	 * @param int $off   Value offset.
	 * @param int $base  Pointer base.
	 * @param int $depth Nesting depth.
	 * @return int|null
	 */
	private function skip( int $off, int $base, int $depth ): ?int {
		$head = $depth > self::MAX_DEPTH ? null : $this->head( $off, $base );

		if ( null === $head ) {
			return null;
		}

		[ $type, $size, $next ] = $head;

		if ( 1 === $type ) {
			return $next;
		}

		if ( 14 === $type ) {
			return $size > 1 ? null : $next;
		}

		if ( 7 === $type || 11 === $type ) {
			$count = 7 === $type ? 2 * $size : $size;

			for ( $i = 0; $i < $count && null !== $next; $i++ ) {
				$next = $this->skip( $next, $base, $depth + 1 );
			}

			return $next;
		}

		$max = self::SCALAR_MAX[ $type ] ?? -1;

		// Unknown types (data cache container, end marker); a double or float of another size.
		if ( -1 === $max || ( 0 !== $max && $size > $max ) || ( ( 3 === $type || 15 === $type ) && $size !== $max ) ) {
			return null;
		}

		return $size > $this->end - $next ? null : $next + $size;
	}

	/**
	 * Type, size and payload offset of the value at $off; for a pointer: [1, absolute target, offset after it].
	 *
	 * @param int $off  Value offset.
	 * @param int $base Pointer base.
	 * @return array{0: int, 1: int, 2: int}|null
	 */
	private function head( int $off, int $base ): ?array {
		$ctrl = ++$this->steps > self::MAX_STEPS ? null : $this->bytes( $off, 1 );

		if ( null === $ctrl ) {
			return null;
		}

		$ctrl = ord( $ctrl );
		$type = $ctrl >> 5;
		++$off;

		if ( 1 === $type ) {
			$len = ( ( $ctrl >> 3 ) & 3 ) + 1;
			$raw = $this->bytes( $off, $len );

			if ( null === $raw ) {
				return null;
			}

			$value = 4 === $len ? 0 : $ctrl & 7;

			for ( $i = 0; $i < $len; $i++ ) {
				$value = ( $value << 8 ) | ord( $raw[ $i ] );
			}

			return [ 1, $base + $value + self::POINTER_BIAS[ $len ], $off + $len ];
		}

		if ( 0 === $type ) {
			$ext = $this->bytes( $off, 1 );

			if ( null === $ext || ord( $ext ) < 1 || ord( $ext ) > 8 ) {
				return null;
			}

			$type = 7 + ord( $ext );
			++$off;
		}

		$size = $ctrl & 0x1F;

		if ( $size > 28 ) {
			$len = $size - 28;
			$raw = $this->bytes( $off, $len );

			if ( null === $raw ) {
				return null;
			}

			$size = self::SIZE_BIAS[ $size ] + self::uint( $raw );
			$off += $len;
		}

		return [ $type, $size, $off ];
	}

	/**
	 * $len bytes at $off below the readable end, through a small page cache; null past the end or on a short read.
	 *
	 * @param int $off Offset.
	 * @param int $len Length.
	 * @return string|null
	 */
	private function bytes( int $off, int $len ): ?string {
		if ( $off < 0 || $len < 0 || $off > $this->end - $len ) {
			return null;
		}

		$out = '';

		while ( $len > 0 ) {
			$page = intdiv( $off, self::PAGE );

			if ( ! isset( $this->pages[ $page ] ) ) {
				$start = $page * self::PAGE;
				$want  = min( self::PAGE, $this->size - $start );

				if ( $want < 1 ) {
					return null;
				}

				if ( count( $this->pages ) >= self::MAX_PAGES ) {
					$this->pages = [];
				}

				$chunk = 0 === fseek( $this->fh, $start ) ? fread( $this->fh, $want ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Random-access read.

				// A file cut short since the open.
				if ( ! is_string( $chunk ) || strlen( $chunk ) !== $want ) {
					return null;
				}

				$this->pages[ $page ] = $chunk;
			}

			$at   = $off - $page * self::PAGE;
			$take = min( $len, self::PAGE - $at );
			$out .= substr( $this->pages[ $page ], $at, $take );
			$off += $take;
			$len -= $take;
		}

		return $out;
	}

	/**
	 * Big-endian unsigned integer of up to 8 bytes (the caller keeps 8-byte values below 2^63).
	 *
	 * @param string $raw Bytes.
	 * @return int
	 */
	private static function uint( string $raw ): int {
		$value = 0;
		$len   = strlen( $raw );

		for ( $i = 0; $i < $len; $i++ ) {
			$value = ( $value << 8 ) | ord( $raw[ $i ] );
		}

		return $value;
	}
}
