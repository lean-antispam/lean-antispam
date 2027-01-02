<?php
/**
 * Builds Core value objects from a WordPress request.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Adapter;

use AntiSpam\Core\Domain\Content;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\Submission;
use AntiSpam\Core\Domain\SubmissionId;
use AntiSpam\Core\Domain\SubmissionKind;
use AntiSpam\Core\Domain\UserAgent;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;

/**
 * The only class allowed to read superglobals (T1.6): everything above it gets typed values.
 */
final class WpRequestFactory {

	/**
	 * Hidden field carrying the form render timestamp.
	 */
	public const TIMESTAMP_FIELD = 'antispam_ts';

	/**
	 * Honeypot field names checked by the honeypot detector.
	 *
	 * @var list<string>
	 */
	public const HONEYPOT_FIELDS = array( 'antispam_hp', 'website_url_confirm' );

	/**
	 * Builds the factory.
	 *
	 * @param ClockInterface    $clock Injected clock.
	 * @param array<int,string> $trustedProxies Proxy IPs whose forwarding headers are honoured.
	 */
	public function __construct(
		private readonly ClockInterface $clock,
		private readonly array $trustedProxies = array()
	) {
	}

	/**
	 * Builds a submission from already-extracted fields.
	 *
	 * @param SubmissionKind      $kind Entry point kind.
	 * @param array<string,mixed> $fields Raw field values (already unslashed by the caller).
	 * @param string              $contentField Field holding the free text.
	 * @param string              $emailField Field holding the email address.
	 * @return Submission
	 */
	public function fromFields(
		SubmissionKind $kind,
		array $fields,
		string $contentField = 'comment',
		string $emailField = 'email'
	): Submission {
		$contentField_value = $fields[ $contentField ] ?? null;
		$emailField_value   = $fields[ $emailField ] ?? null;
		$content            = \is_string( $contentField_value ) ? $contentField_value : '';
		$email              = \is_string( $emailField_value ) ? $emailField_value : '';
		$meta               = array();

		foreach ( self::HONEYPOT_FIELDS as $honeypot ) {
			$value = $fields[ $honeypot ] ?? null;

			if ( \is_string( $value ) && '' !== $value ) {
				$meta[ $honeypot ] = $value;
			}
		}

		$stamp = $fields[ self::TIMESTAMP_FIELD ] ?? null;

		if ( \is_string( $stamp ) && 1 === \preg_match( '/^\d{9,12}$/', $stamp ) ) {
			$meta['form_age_seconds'] = (string) \max( 0, $this->clock->now()->getTimestamp() - (int) $stamp );
		}

		$serverAgent = isset( $_SERVER['HTTP_USER_AGENT'] )
			? \sanitize_text_field( \wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) )
			: '';

		$agentField = $fields['user_agent'] ?? null;
		$userAgent  = \is_string( $agentField ) ? $agentField : $serverAgent;

		return new Submission(
			SubmissionId::fromString( $this->requestId() ),
			$kind,
			$this->clientIp(),
			EmailAddress::isValid( $email ) ? EmailAddress::fromString( $email ) : null,
			UserAgent::fromString( $userAgent ),
			Content::fromString( $content ),
			$meta,
			new DateTimeImmutable( '@' . $this->clock->now()->getTimestamp() )
		);
	}

	/**
	 * Field names a guard collects from a form: honeypot traps plus the render timestamp.
	 *
	 * @return list<string>
	 */
	public static function trapFields(): array {
		return array( self::HONEYPOT_FIELDS[0], self::HONEYPOT_FIELDS[1], self::TIMESTAMP_FIELD );
	}

	/**
	 * Reads sanitised POST fields from the current request (the only $_POST reader in the codebase).
	 *
	 * @param list<string> $names Field names.
	 * @return array<string,string>
	 */
	public function postedFields( array $names ): array {
		$fields = array();

		foreach ( $names as $name ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only scoring input; nonces are verified by the caller (WP core forms, WooCommerce, settings API).
			if ( ! isset( $_POST[ $name ] ) || ! \is_string( $_POST[ $name ] ) ) {
				continue;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- see above: caller owns nonce verification.
			$fields[ $name ] = \sanitize_text_field( \wp_unslash( $_POST[ $name ] ) );
		}

		return $fields;
	}

	/**
	 * Builds the per-request context.
	 *
	 * @return Context
	 */
	public function context(): Context {
		$locale = \function_exists( 'determine_locale' ) ? \determine_locale() : 'en_US';

		return new Context(
			$this->siteId(),
			$this->callerCanModerate(),
			'uk' === $locale ? 'uk' : (string) \preg_replace( '/^([a-z]{2,3})(_[A-Z]{2})?$/', '$1$2', $locale ),
			$this->requestId(),
			$this->clock
		);
	}

	/**
	 * Whether the current caller may moderate the site: administrator or comment moderator.
	 *
	 * An owner must not fight their own plugin. The score is still computed and logged, but the action
	 * is coerced to `allow` with reason `trusted_user` (ADR-097) — this is the fix for the most common
	 * complaint in every competitor's reviews: "it blocked my own comment".
	 *
	 * @return bool
	 */
	private function callerCanModerate(): bool {
		if ( ! \function_exists( 'is_user_logged_in' ) || ! \is_user_logged_in() ) {
			return false;
		}

		if ( ! \function_exists( 'current_user_can' ) ) {
			return false;
		}

		return \current_user_can( 'manage_options' ) || \current_user_can( 'moderate_comments' );
	}

	/**
	 * Client address, honouring forwarding headers only from trusted proxies (T8.9).
	 *
	 * @return IpAddress|null
	 */
	public function clientIp(): ?IpAddress {
		$remote = isset( $_SERVER['REMOTE_ADDR'] )
			? \sanitize_text_field( \wp_unslash( $_SERVER['REMOTE_ADDR'] ) )
			: '';

		if ( '' === $remote || ! IpAddress::isValid( $remote ) ) {
			return null;
		}

		if ( array() === $this->trustedProxies || ! \in_array( $remote, $this->trustedProxies, true ) ) {
			return IpAddress::fromString( $remote );
		}

		$forwarded = isset( $_SERVER['HTTP_X_FORWARDED_FOR'] )
			? \sanitize_text_field( \wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) )
			: '';
		$parts     = \explode( ',', $forwarded );
		$first     = \trim( $parts[0] );

		return IpAddress::isValid( $first ) ? IpAddress::fromString( $first ) : IpAddress::fromString( $remote );
	}

	/**
	 * Opaque correlation id for the current request.
	 *
	 * @return string
	 */
	public function requestId(): string {
		$serverRaw = isset( $_SERVER['UNIQUE_ID'] ) && \is_string( $_SERVER['UNIQUE_ID'] )
			? \sanitize_text_field( \wp_unslash( $_SERVER['UNIQUE_ID'] ) )
			: '';
		$raw       = $serverRaw;

		if ( '' === $raw ) {
			$raw = \function_exists( 'wp_generate_uuid4' ) ? \wp_generate_uuid4() : 'req';
		}

		$clean = (string) \preg_replace( '/[^A-Za-z0-9._:-]/', '', $raw );

		return '' === $clean ? 'req' : \substr( $clean, 0, 64 );
	}

	/**
	 * Opaque site identifier: a hash, never a URL or a name.
	 *
	 * @return string
	 */
	public function siteId(): string {
		$home = \function_exists( 'home_url' ) ? \home_url( '/' ) : 'site';
		$salt = \function_exists( 'wp_salt' ) ? \wp_salt( 'auth' ) : 'salt';

		return \substr( \hash_hmac( 'sha256', $home, $salt ), 0, 16 );
	}
}
