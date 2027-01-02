<?php
/**
 * Parsed dataset manifest: what the publisher says each file should hash to.
 *
 * @package AntiSpam\Shared
 */

declare( strict_types = 1 );

namespace AntiSpam\Shared;

/**
 * The manifest is the trust anchor of the update channel (docs/PLAN-FINDINGS.md F2): a payload is
 * written only when its sha256 *and* its size match the entry, so a hijacked response, a truncated
 * download or a half-written file can never replace a list that works.
 *
 * `null` everywhere means "I do not know" — never "valid": an unreadable or malformed manifest must
 * stop the channel, not wave it through.
 */
final class DatasetManifest {

	/**
	 * Builds a manifest from validated entries.
	 *
	 * @param array<string,array{sha256:string,bytes:int}> $entries File name => hash and size.
	 */
	private function __construct( private readonly array $entries ) {
	}

	/**
	 * Parses a manifest payload.
	 *
	 * @param string $raw JSON payload.
	 * @return self|null Null when the payload is not a usable manifest.
	 */
	public static function fromJson( string $raw ): ?self {
		$decoded = \json_decode( $raw, true );

		if ( ! \is_array( $decoded ) || ! isset( $decoded['datasets'] ) || ! \is_array( $decoded['datasets'] ) ) {
			return null;
		}

		$entries = array();

		foreach ( $decoded['datasets'] as $file => $entry ) {
			if ( ! \is_string( $file ) || ! \is_array( $entry ) ) {
				// One broken entry must not be read as "no entry": skip it, keep the rest.
				continue;
			}

			$sha   = $entry['sha256'] ?? null;
			$bytes = $entry['bytes'] ?? null;

			if ( ! \is_string( $sha ) || 1 !== \preg_match( '/^[a-f0-9]{64}$/', \strtolower( $sha ) ) ) {
				continue;
			}

			if ( ! \is_int( $bytes ) || $bytes < 1 ) {
				continue;
			}

			$entries[ $file ] = array(
				'sha256' => \strtolower( $sha ),
				'bytes'  => $bytes,
			);
		}

		return array() === $entries ? null : new self( $entries );
	}

	/**
	 * Reads a manifest file from disk.
	 *
	 * @param string $path Absolute path.
	 * @return self|null Null when the file is missing or unusable.
	 */
	public static function fromFile( string $path ): ?self {
		if ( ! \is_readable( $path ) ) {
			return null;
		}

		$raw = \file_get_contents( $path );

		return \is_string( $raw ) ? self::fromJson( $raw ) : null;
	}

	/**
	 * Expected hash of one file.
	 *
	 * @param string $file Manifest entry name, e.g. "tor-exit-nodes.json".
	 * @return string|null Null when the manifest says nothing about it.
	 */
	public function sha256( string $file ): ?string {
		return $this->entries[ $file ]['sha256'] ?? null;
	}

	/**
	 * Expected size of one file.
	 *
	 * @param string $file Manifest entry name.
	 * @return int|null Null when the manifest says nothing about it.
	 */
	public function bytes( string $file ): ?int {
		return $this->entries[ $file ]['bytes'] ?? null;
	}

	/**
	 * Every file the manifest publishes, as name => hash.
	 *
	 * @return array<string,string>
	 */
	public function entries(): array {
		$map = array();

		foreach ( $this->entries as $file => $entry ) {
			$map[ $file ] = $entry['sha256'];
		}

		return $map;
	}

	/**
	 * Whether a payload is exactly what the publisher signed for this file.
	 *
	 * Size is checked before the hash so a truncated download is rejected without hashing it.
	 *
	 * @param string $file Manifest entry name.
	 * @param string $payload Raw body.
	 * @return bool
	 */
	public function accepts( string $file, string $payload ): bool {
		$expected = $this->sha256( $file );

		if ( null === $expected || $this->bytes( $file ) !== \strlen( $payload ) ) {
			return false;
		}

		return \hash_equals( $expected, \hash( 'sha256', $payload ) );
	}
}
