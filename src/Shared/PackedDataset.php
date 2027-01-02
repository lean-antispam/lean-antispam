<?php
/**
 * The compiled dataset format: a Bloom gate and a sorted hash index instead of decoded JSON (ADR-090).
 *
 * @package AntiSpam\Shared
 */

declare( strict_types = 1 );

namespace AntiSpam\Shared;

use InvalidArgumentException;

/**
 * Loading the 977 KB JSON cost 8.5 MB of memory and 34 ms per request for a lookup that happens once
 * per event. Two compiled artifacts replace it:
 *
 * - `.bloom` — 67 KB, answers "definitely not here" for almost every ordinary visitor in 0.03 ms.
 * - `.idx` — 451 KB of sorted 8-byte truncated sha256, read only when the Bloom filter says "maybe",
 *   and it answers exactly (16 comparisons, 0.002 ms).
 *
 * Both carry a 16-byte header, so a truncated or foreign file is a loud error instead of a wrong
 * answer: "not in the list" is a decision this product must never make by accident.
 *
 * 8 bytes — not 6 — because n²/2⁶⁵ ≈ 9·10⁻¹¹ collisions for 57 702 domains; 4 bytes would collide once
 * per ~77 000 events, and a wrong block is exactly what the product promises never to do.
 */
final class PackedDataset {

	/**
	 * Header magic of the Bloom artifact.
	 */
	public const BLOOM_MAGIC = 'LASPBLM1';

	/**
	 * Header magic of the index artifact.
	 */
	public const INDEX_MAGIC = 'LASPIDX1';

	/**
	 * Bytes in each artifact header: magic (8) + two fields (4 each).
	 */
	public const HEADER_BYTES = 16;

	/**
	 * Bytes per index entry.
	 */
	public const HASH_BYTES = 8;

	/**
	 * Default false-positive probability the bit count is computed for.
	 */
	public const DEFAULT_FALSE_POSITIVE = 0.01;

	/**
	 * Upper bound on hash functions, so a hostile parameter cannot turn one lookup into a loop.
	 */
	public const MAX_HASHES = 16;

	/**
	 * Bloom bits, without the header.
	 *
	 * @var string
	 */
	private readonly string $bits;

	/**
	 * Sorted 8-byte hashes, without the header.
	 *
	 * @var string
	 */
	private readonly string $index;

	/**
	 * Use open() or compile().
	 *
	 * @param string $bits Bloom bit array.
	 * @param string $index Sorted hashes.
	 * @param int    $bitCount Bits in the filter.
	 * @param int    $hashes Hash functions used.
	 */
	private function __construct(
		string $bits,
		string $index,
		private readonly int $bitCount,
		private readonly int $hashes
	) {
		$this->bits  = $bits;
		$this->index = $index;
	}

	/**
	 * Builds both artifacts from the values of one dataset.
	 *
	 * Deterministic on purpose: the same input must produce the same bytes, or `release:check` cannot
	 * prove the shipped artifact was built from the shipped JSON (ADR-073).
	 *
	 * @param iterable<mixed> $values Dataset entries; anything that is not a non-empty string is ignored.
	 * @param float           $falsePositive Target false-positive rate.
	 * @return array{bloom:string, idx:string} Artifact bodies, headers included.
	 */
	public static function compile( iterable $values, float $falsePositive = self::DEFAULT_FALSE_POSITIVE ): array {
		$hashes = array();

		foreach ( $values as $value ) {
			if ( \is_string( $value ) && '' !== $value ) {
				$hashes[] = \substr( \hash( 'sha256', $value, true ), 0, self::HASH_BYTES );
			}
		}

		$count = \count( $hashes );
		$sizes = self::sizes( $count, $falsePositive );

		\sort( $hashes, \SORT_STRING );

		$bitCount = $sizes['bits'];
		$k        = $sizes['hashes'];
		$bits     = \str_repeat( "\0", (int) \ceil( $bitCount / 8 ) );

		foreach ( $hashes as $hash ) {
			foreach ( self::positions( $hash, $bitCount, $k ) as $bit ) {
				$byte          = \intdiv( $bit, 8 );
				$bits[ $byte ] = \chr( \ord( $bits[ $byte ] ) | ( 1 << ( $bit % 8 ) ) );
			}
		}

		return array(
			'bloom' => self::BLOOM_MAGIC . \pack( 'N', $bitCount ) . \chr( $k ) . "\0\0\0" . $bits,
			'idx'   => self::INDEX_MAGIC . \chr( self::HASH_BYTES ) . "\0\0\0" . \pack( 'N', $count ) . \implode( '', $hashes ),
		);
	}

	/**
	 * Opens a pair of artifacts.
	 *
	 * @param string $bloom Bloom artifact, header included.
	 * @param string $index Index artifact, header included.
	 * @return self
	 * @throws InvalidArgumentException When either artifact is truncated, foreign or inconsistent.
	 */
	public static function open( string $bloom, string $index ): self {
		if ( \strlen( $bloom ) < self::HEADER_BYTES || \strlen( $index ) < self::HEADER_BYTES ) {
			throw new InvalidArgumentException( 'dataset artifact is shorter than its header' );
		}

		if ( self::BLOOM_MAGIC !== \substr( $bloom, 0, 8 ) || self::INDEX_MAGIC !== \substr( $index, 0, 8 ) ) {
			throw new InvalidArgumentException( 'dataset artifact has a foreign header' );
		}

		$bitCount = self::uint32( \substr( $bloom, 8, 4 ) );
		$k        = \ord( $bloom[12] );

		$expectedBits = (int) \ceil( $bitCount / 8 );

		if ( $bitCount < 1 || \strlen( $bloom ) - self::HEADER_BYTES !== $expectedBits ) {
			throw new InvalidArgumentException( 'dataset bloom artifact is truncated' );
		}

		if ( $k < 1 || $k > self::MAX_HASHES ) {
			throw new InvalidArgumentException( 'dataset bloom artifact has an implausible hash count' );
		}

		$width = \ord( $index[8] );

		$count = self::uint32( \substr( $index, 12, 4 ) );

		if ( self::HASH_BYTES !== $width || \strlen( $index ) - self::HEADER_BYTES !== $count * self::HASH_BYTES ) {
			throw new InvalidArgumentException( 'dataset index artifact is truncated' );
		}

		return new self(
			\substr( $bloom, self::HEADER_BYTES ),
			\substr( $index, self::HEADER_BYTES ),
			$bitCount,
			$k
		);
	}

	/**
	 * Exact membership: the Bloom gate first, the sorted index only when it says "maybe".
	 *
	 * @param string $value Entry to look for.
	 * @return bool
	 */
	public function contains( string $value ): bool {
		if ( ! $this->mightContain( $value ) ) {
			return false;
		}

		$needle = \substr( \hash( 'sha256', $value, true ), 0, self::HASH_BYTES );
		$low    = 0;
		$high   = \intdiv( \strlen( $this->index ), self::HASH_BYTES ) - 1;

		while ( $low <= $high ) {
			$middle = \intdiv( $low + $high, 2 );
			$probe  = \substr( $this->index, $middle * self::HASH_BYTES, self::HASH_BYTES );
			$order  = \strcmp( $probe, $needle );

			if ( 0 === $order ) {
				return true;
			}

			if ( $order < 0 ) {
				$low = $middle + 1;
			} else {
				$high = $middle - 1;
			}
		}

		return false;
	}

	/**
	 * The Bloom half on its own: `false` is a final answer, `true` means "ask the index".
	 *
	 * @param string $value Entry to look for.
	 * @return bool
	 */
	public function mightContain( string $value ): bool {
		$hash = \substr( \hash( 'sha256', $value, true ), 0, self::HASH_BYTES );

		foreach ( self::positions( $hash, $this->bitCount, $this->hashes ) as $bit ) {
			if ( 0 === ( \ord( $this->bits[ \intdiv( $bit, 8 ) ] ) & ( 1 << ( $bit % 8 ) ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Entries the index was built from — known without reading the JSON, which is the point of the
	 * count field in the header.
	 *
	 * @return int
	 */
	public function count(): int {
		return \intdiv( \strlen( $this->index ), self::HASH_BYTES );
	}

	/**
	 * Bits in the filter.
	 *
	 * @return int
	 */
	public function bitCount(): int {
		return $this->bitCount;
	}

	/**
	 * Hash functions the filter was built with.
	 *
	 * @return int
	 */
	public function hashCount(): int {
		return $this->hashes;
	}

	/**
	 * Bit count and hash count for a dataset of `$count` entries at `$falsePositive`.
	 *
	 * @param int   $count Entries.
	 * @param float $falsePositive Target false-positive rate.
	 * @return array{bits:int,hashes:int}
	 */
	public static function sizes( int $count, float $falsePositive = self::DEFAULT_FALSE_POSITIVE ): array {
		$rate = \min( 0.5, \max( 1.0E-6, $falsePositive ) );
		$n    = \max( 1, $count );
		$bits = (int) \ceil( -$n * \log( $rate ) / ( \log( 2 ) ** 2 ) );
		$k    = (int) \round( $bits / $n * \log( 2 ) );

		return array(
			'bits'   => \max( 8, $bits ),
			'hashes' => \max( 1, \min( self::MAX_HASHES, $k ) ),
		);
	}

	/**
	 * Big-endian 32-bit integer from four bytes, zero when the bytes are short.
	 *
	 * @param string $bytes Four bytes.
	 * @return int
	 */
	private static function uint32( string $bytes ): int {
		$unpacked = \unpack( 'Nvalue', $bytes );

		return \is_array( $unpacked ) && isset( $unpacked['value'] ) && \is_int( $unpacked['value'] ) ? $unpacked['value'] : 0;
	}

	/**
	 * Bit positions of one 8-byte hash: Kirsch–Mitzenmacher double hashing over two 32-bit halves.
	 *
	 * The step is forced odd so it is coprime with any even bit count, which keeps the probe sequence
	 * from cycling through a handful of bytes.
	 *
	 * @param string $hash 8-byte hash.
	 * @param int    $bits Bit count.
	 * @param int    $k Hash functions.
	 * @return list<int>
	 */
	private static function positions( string $hash, int $bits, int $k ): array {
		$h1   = self::uint32( \substr( $hash, 0, 4 ) ) % $bits;
		$step = ( self::uint32( \substr( $hash, 4, 4 ) ) % $bits ) | 1;
		$out  = array();

		for ( $i = 0; $i < $k; $i++ ) {
			$out[] = ( $h1 + $i * $step ) % $bits;
		}

		return $out;
	}
}
