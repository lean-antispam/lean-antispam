<?php
/**
 * Deterministic synthetic corpus builder for the quality gate (docs/TESTING.md T4).
 *
 * @package AntiSpam\Tests\Corpus
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Corpus\Support;

use AntiSpam\Core\Domain\Content;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\Submission;
use AntiSpam\Core\Domain\SubmissionId;
use AntiSpam\Core\Domain\SubmissionKind;
use AntiSpam\Core\Domain\UserAgent;
use AntiSpam\Core\Detector\TimeTrapDetector;
use DateTimeImmutable;

/**
 * A *synthetic* corpus proves regression behaviour, not real-world accuracy: every sample is
 * generated from the same patterns the detectors look for, so the numbers here are a floor.
 * Real-world field data replaces this in S10 (see docs/PLAN.md).
 */
final class CorpusGenerator {

	/**
	 * Disposable domains used by generated spam samples.
	 *
	 * @var list<string>
	 */
	public const DISPOSABLE_DOMAINS = array( 'mailinator.com', 'guerrillamail.com', '10minutemail.com', 'yopmail.com' );

	/**
	 * Tor-ish addresses used by generated spam samples.
	 *
	 * @var list<string>
	 */
	public const TOR_IPS = array( '100.42.29.161', '100.42.29.162', '185.220.101.1', '171.25.193.25' );

	/**
	 * Clean human comments.
	 *
	 * @var list<string>
	 */
	private const HAM_TEXTS = array(
		'Thanks for the write-up, the part about hook priorities explained a lot.',
		'Дякую за статтю, дуже допомогло з налаштуванням кешу.',
		'Does this also work on multisite? I could not find it in the docs.',
		'We use it on three sites and the checkout flow feels faster now.',
		'Small typo in the second paragraph: "recieve" should be "receive".',
		'Підкажіть, будь ласка, чи є підтримка PHP 8.3?',
		'Great explanation of the trade-offs, especially the latency numbers.',
		'I tested it with our staging site and everything looks stable so far.',
		'Цікаве рішення, але хотілося б більше прикладів коду.',
		'Bookmarked, the part about fail-open behaviour is exactly what we needed.',
	);

	/**
	 * Spammy comments built from the same signals the detectors use.
	 *
	 * @var list<string>
	 */
	private const SPAM_TEXTS = array(
		'BUY NOW!!! cheapest viagra casino bitcoin http://a.example http://b.example http://c.example',
		'CHEAP LOAN GUARANTEED crypto click here http://x.example http://y.example http://z.example',
		'Заходите на наш сайт, займ без відмови, казино, ставки http://s1.example http://s2.example',
		'SEOOO services work from home free money http://seo.example http://seo2.example http://seo3.example',
		'weight loss guaranteed no prescription http://pill.example http://pill2.example http://pill3.example',
	);

	/**
	 * Internal PRNG state, so the corpus is reproducible without touching global mt_rand().
	 *
	 * @var int
	 */
	private int $state;

	/**
	 * Builds a generator.
	 *
	 * @param int $seed Deterministic seed.
	 */
	public function __construct( int $seed = 20261209 ) {
		$this->state = $seed;
	}

	/**
	 * Generates cases.
	 *
	 * @param int $count How many cases.
	 * @return list<array{label:string,submission:Submission}>
	 */
	public function cases( int $count ): array {
		$cases = array();

		for ( $index = 0; $index < $count; $index++ ) {
			$isSpam = 0 === $index % 2;

			$cases[] = array(
				'label'      => $isSpam ? 'spam' : 'ham',
				'submission' => $isSpam ? $this->spam( $index ) : $this->ham( $index ),
			);
		}

		return $cases;
	}

	/**
	 * Clean submission.
	 *
	 * @param int $index Case index.
	 * @return Submission
	 */
	private function ham( int $index ): Submission {
		$texts = self::HAM_TEXTS;

		return $this->build(
			$index,
			$texts[ $this->next( \count( $texts ) ) ],
			'human@example.com',
			'198.51.100.' . ( 1 + $this->next( 200 ) ),
			array( 'form_age_seconds' => (string) ( 20 + $this->next( 400 ) ) )
		);
	}

	/**
	 * Spammy submission: one to three independent signals, like real bots produce.
	 *
	 * @param int $index Case index.
	 * @return Submission
	 */
	private function spam( int $index ): Submission {
		$meta  = array( 'form_age_seconds' => (string) ( 20 + $this->next( 400 ) ) );
		$texts = self::SPAM_TEXTS;
		$text  = $texts[ $this->next( \count( $texts ) ) ];
		$email = 'human@example.com';
		$ip    = '198.51.100.' . ( 1 + $this->next( 200 ) );

		switch ( $this->next( 4 ) ) {
			case 0:
				$meta['honeypot'] = 'http://bot.example';
				break;
			case 1:
				$email = 'bot@' . self::DISPOSABLE_DOMAINS[ $this->next( \count( self::DISPOSABLE_DOMAINS ) ) ];
				break;
			case 2:
				$ip = self::TOR_IPS[ $this->next( \count( self::TOR_IPS ) ) ];
				break;
			default:
				$meta[ TimeTrapDetector::META_KEY ] = (string) $this->next( 2 );
				$text                               = 'click here http://only.example';
				break;
		}

		return $this->build( $index, $text, $email, $ip, $meta );
	}

	/**
	 * Assembles a submission.
	 *
	 * @param int                  $index Case index.
	 * @param string               $text Content.
	 * @param string               $email Address.
	 * @param string               $ip Address.
	 * @param array<string,string> $meta Meta.
	 * @return Submission
	 */
	private function build( int $index, string $text, string $email, string $ip, array $meta ): Submission {
		return new Submission(
			SubmissionId::fromString( 'corpus-' . $index ),
			SubmissionKind::Comment,
			IpAddress::fromString( $ip ),
			EmailAddress::fromString( $email ),
			UserAgent::fromString( 'Mozilla/5.0 (X11; Linux x86_64) Firefox/127.0' ),
			Content::fromString( $text ),
			$meta,
			new DateTimeImmutable( '2026-01-01T00:00:00+00:00' )
		);
	}

	/**
	 * Deterministic pseudo-random integer in [0, $max).
	 *
	 * @param int $max Exclusive upper bound.
	 * @return int
	 */
	private function next( int $max ): int {
		$this->state = ( $this->state * 1103515245 + 12345 ) % 2147483648;

		return $max > 0 ? $this->state % $max : 0;
	}
}
