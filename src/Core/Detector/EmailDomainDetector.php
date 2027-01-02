<?php
/**
 * Email domain signal: does the domain accept mail, and is the mailbox a role account? (P7.4)
 *
 * @package AntiSpam\Core\Detector
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Detector;

use AntiSpam\Core\Contract\DatasetProviderInterface;
use AntiSpam\Core\Contract\DetectorInterface;
use AntiSpam\Core\Contract\DnsResolverInterface;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\DatasetId;
use AntiSpam\Core\Domain\Detection;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\DnsAnswer;
use AntiSpam\Core\Domain\DnsLookupStatus;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Core\Domain\Submission;
use AntiSpam\Core\Domain\SubmissionKind;
use AntiSpam\Core\Support\PublicDomain;
use Throwable;

/**
 * Two signals, deliberately unequal:
 *
 * - a domain with no way to receive mail is strong, but never strong enough to block on its own
 *   (60 < the 70 block threshold): a small host with a misconfigured zone must not lose a customer;
 * - a role mailbox (`info@`, `noreply@`) is weak, and only gets noticeable next to a disposable
 *   domain, where the two together mean "a form filled by a script".
 *
 * Fail-open is structural, not a special case: any resolver trouble arrives as
 * `DnsLookupStatus::Unknown` and produces no signal at all (ADR-103).
 */
final class EmailDomainDetector implements DetectorInterface {

	/**
	 * Weight of a domain that cannot receive mail: review, never block, on its own.
	 */
	public const WEIGHT_NO_MX = 60;

	/**
	 * Weight of a role mailbox on a working domain.
	 */
	public const WEIGHT_ROLE = 20;

	/**
	 * Weight of a role mailbox on a domain the disposable list already knows.
	 */
	public const WEIGHT_ROLE_DISPOSABLE = 35;

	/**
	 * Local parts that are shared by definition, so they say nothing about the person.
	 *
	 * @var list<string>
	 */
	private const ROLE_MAILBOXES = array(
		'abuse',
		'admin',
		'billing',
		'contact',
		'hello',
		'hostmaster',
		'info',
		'jobs',
		'mail',
		'marketing',
		'no-reply',
		'noreply',
		'office',
		'postmaster',
		'root',
		'sales',
		'support',
		'webmaster',
	);

	/**
	 * Builds the detector.
	 *
	 * @param DnsResolverInterface          $resolver DNS port, real or null.
	 * @param DatasetProviderInterface|null $datasets Optional disposable list, used to sharpen the role signal.
	 */
	public function __construct(
		private readonly DnsResolverInterface $resolver,
		private readonly ?DatasetProviderInterface $datasets = null
	) {
	}

	/**
	 * Detector identity.
	 *
	 * @return DetectorKey
	 */
	public function key(): DetectorKey {
		return DetectorKey::fromString( 'email_domain' );
	}

	/**
	 * Submissions that carry an email address.
	 *
	 * @param SubmissionKind $kind Entry point kind.
	 * @return bool
	 */
	public function supports( SubmissionKind $kind ): bool {
		return \in_array(
			$kind,
			array( SubmissionKind::Registration, SubmissionKind::Checkout, SubmissionKind::ContactForm, SubmissionKind::Comment ),
			true
		);
	}

	/**
	 * Reports undeliverable domains and role mailboxes.
	 *
	 * @param Submission $submission Submission.
	 * @param Context    $context Ambient facts.
	 * @return Detection
	 */
	public function inspect( Submission $submission, Context $context ): Detection {
		unset( $context );

		$email = $submission->email();

		if ( null === $email ) {
			return Detection::none( $this->key() );
		}

		$domain = $email->domain();

		if ( ! PublicDomain::isPublic( $domain ) ) {
			return Detection::none( $this->key() );
		}

		$evidence = array( 'domain_hash' => \substr( \hash( 'sha256', $domain ), 0, 12 ) );
		$status   = $this->status( $domain );

		if ( DnsLookupStatus::Missing === $status ) {
			return new Detection(
				$this->key(),
				self::WEIGHT_NO_MX,
				Reason::EmailDomainMissing,
				$evidence + array( 'mx' => 'none' )
			);
		}

		if ( ! \in_array( $email->localPart(), self::ROLE_MAILBOXES, true ) ) {
			return Detection::none( $this->key() );
		}

		$disposable = $this->isDisposable( $domain );

		return new Detection(
			$this->key(),
			$disposable ? self::WEIGHT_ROLE_DISPOSABLE : self::WEIGHT_ROLE,
			Reason::RoleMailbox,
			$evidence + array(
				'mailbox'    => 'role',
				'disposable' => $disposable ? 'yes' : 'no',
			)
		);
	}

	/**
	 * Asks the resolver without ever letting it break a submission.
	 *
	 * @param string $domain Domain.
	 * @return DnsLookupStatus
	 */
	private function status( string $domain ): DnsLookupStatus {
		try {
			return $this->resolver->mx( $domain )->status();
		} catch ( Throwable ) {
			// A broken resolver is our problem, not the visitor's (T9.9, ADR-103).
			return DnsLookupStatus::Unknown;
		}
	}

	/**
	 * Whether the domain is on the disposable list, when one was injected.
	 *
	 * @param string $domain Domain.
	 * @return bool
	 */
	private function isDisposable( string $domain ): bool {
		if ( null === $this->datasets ) {
			return false;
		}

		return $this->datasets->has(
			DatasetId::fromString( DisposableEmailDetector::DATASET ),
			Subject::fromDomain( $domain )
		);
	}
}
