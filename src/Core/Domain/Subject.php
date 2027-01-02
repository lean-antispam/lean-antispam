<?php
/**
 * Non-identifying subject of a lookup: what datasets and suppression lists are keyed by.
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

use InvalidArgumentException;

/**
 * A subject never leaves the site unhashed: `hash()` is the only supported export form.
 */
final class Subject {

	public const KIND_IP     = 'ip';
	public const KIND_EMAIL  = 'email';
	public const KIND_DOMAIN = 'domain';
	public const KIND_HASH   = 'hash';

	/**
	 * Kind constant.
	 *
	 * @var string
	 */
	private readonly string $kind;

	/**
	 * Normalised value.
	 *
	 * @var string
	 */
	private readonly string $value;

	/**
	 * Use a factory.
	 *
	 * @param string $kind Kind constant.
	 * @param string $value Non-empty value.
	 *
	 * @throws InvalidArgumentException When the argument is invalid.
	 */
	private function __construct( string $kind, string $value ) {
		if ( '' === $value ) {
			throw new InvalidArgumentException( 'Subject value must not be empty.' );
		}

		$this->kind  = $kind;
		$this->value = $value;
	}

	/**
	 * IP subject (anonymised form is recommended, see IpAddress::anonymized()).
	 *
	 * @param IpAddress $ip Address.
	 * @return self
	 */
	public static function fromIp( IpAddress $ip ): self {
		return new self( self::KIND_IP, (string) $ip );
	}

	/**
	 * Email subject.
	 *
	 * @param EmailAddress $email Address.
	 * @return self
	 */
	public static function fromEmail( EmailAddress $email ): self {
		return new self( self::KIND_EMAIL, $email->normalized() );
	}

	/**
	 * Domain subject.
	 *
	 * @param string $domain Domain name.
	 * @return self
	 */
	public static function fromDomain( string $domain ): self {
		return new self( self::KIND_DOMAIN, \strtolower( \trim( $domain, ". \t\n\r\0\x0B" ) ) );
	}

	/**
	 * Already-hashed subject.
	 *
	 * @param string $hash Hex hash.
	 * @return self
	 */
	public static function fromHash( string $hash ): self {
		return new self( self::KIND_HASH, $hash );
	}

	/**
	 * Kind constant.
	 *
	 * @return string
	 */
	public function kind(): string {
		return $this->kind;
	}

	/**
	 * Normalised value.
	 *
	 * @return string
	 */
	public function value(): string {
		return $this->value;
	}

	/**
	 * Dataset lookup key, e.g. "ip:203.0.113.0".
	 *
	 * @return string
	 */
	public function key(): string {
		return $this->kind . ':' . $this->value;
	}

	/**
	 * HMAC used for storage and federation — the only form allowed to leave the site.
	 *
	 * @param string $salt Per-site secret.
	 * @return string
	 */
	public function hash( string $salt ): string {
		return \hash_hmac( 'sha256', $this->key(), $salt );
	}

	/**
	 * Equality.
	 *
	 * @param self $other Other subject.
	 * @return bool
	 */
	public function equals( self $other ): bool {
		return $this->key() === $other->key();
	}
}
