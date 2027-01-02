<?php
/**
 * One usage event: a name plus flat, non-identifying properties.
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

use InvalidArgumentException;

/**
 * The VO is the only gate between "something happened" and "something is stored": property keys
 * must be slugs, values must be scalars, and keys that name personal data are refused outright
 * (anti-spam domain rule: never store an address, a body or a fingerprint as telemetry).
 */
final class TelemetryEvent {

	/**
	 * Allowed property key shape.
	 */
	public const KEY_PATTERN = '/^[a-z][a-z0-9_]{0,31}$/';

	/**
	 * Longest accepted string property, so a caller cannot smuggle a body through `note`.
	 */
	public const MAX_STRING = 100;

	/**
	 * Property keys that are personal data by name, whatever the caller intends.
	 */
	private const FORBIDDEN_KEYS = array(
		'address',
		'author',
		'content',
		'email',
		'hash',
		'ip',
		'ip_address',
		'subject',
		'url',
		'user_agent',
	);

	/**
	 * Flat properties, already validated.
	 *
	 * @var array<string,string|int|bool>
	 */
	private readonly array $properties;

	/**
	 * Use the named constructors.
	 *
	 * @param TelemetryName                 $name Event name.
	 * @param array<string,string|int|bool> $properties Validated properties.
	 */
	private function __construct(
		private readonly TelemetryName $name,
		array $properties
	) {
		$this->properties = $properties;
	}

	/**
	 * Event with no properties.
	 *
	 * @param TelemetryName $name Event name.
	 * @return self
	 */
	public static function of( TelemetryName $name ): self {
		return new self( $name, array() );
	}

	/**
	 * Copy of this event with one more property.
	 *
	 * @param string          $key Property key.
	 * @param string|int|bool $value Property value.
	 * @return self
	 * @throws InvalidArgumentException When the key names personal data or is not a slug.
	 */
	public function with( string $key, string|int|bool $value ): self {
		if ( ! self::isValidKey( $key ) ) {
			throw new InvalidArgumentException( 'Telemetry property must be a lowercase slug that does not name personal data.' );
		}

		if ( \is_string( $value ) && \strlen( $value ) > self::MAX_STRING ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages go to a log, never to HTML, and this file must stay free of WordPress escaping functions (T1.1/T1.2); the value is a class constant, not user input.
			throw new InvalidArgumentException( 'Telemetry string properties are capped at ' . self::MAX_STRING . ' characters.' );
		}

		$properties         = $this->properties;
		$properties[ $key ] = $value;

		return new self( $this->name, $properties );
	}

	/**
	 * Whether a property may be attached at all.
	 *
	 * Exposed so adapters can document the rule without duplicating the list.
	 *
	 * @param string $key Property key.
	 * @return bool
	 */
	public static function isValidKey( string $key ): bool {
		return 1 === \preg_match( self::KEY_PATTERN, $key ) && ! \in_array( $key, self::FORBIDDEN_KEYS, true );
	}

	/**
	 * Event name.
	 *
	 * @return TelemetryName
	 */
	public function name(): TelemetryName {
		return $this->name;
	}

	/**
	 * Flat properties, never nested.
	 *
	 * @return array<string,string|int|bool>
	 */
	public function properties(): array {
		return $this->properties;
	}
}
