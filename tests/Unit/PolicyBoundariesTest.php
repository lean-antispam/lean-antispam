<?php
/**
 * Second wave of boundary tests for surviving mutants (docs/TESTING.md T11, docs/PLAN.md S6).
 *
 * Focus: the policy and guard layers, where Infection kept flipping comparisons and integers —
 * a threshold that is off by one is a security bug, not a style issue.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Detector\KeywordDetector;
use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Content;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\Detection;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\Score;
use AntiSpam\Core\Engine\DecisionPolicy;
use AntiSpam\Core\Support\UrlGuard;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\SubmissionBuilder;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Exact thresholds, exact weights, exact port lists.
 */
final class PolicyBoundariesTest extends TestCase {

	/**
	 * `>=` at every threshold: 70 blocks, 69 reviews, 50 reviews, 49 challenges, 35 challenges, 34 allows.
	 *
	 * @return void
	 */
	public function test_decision_policy_thresholds_are_inclusive(): void {
		$policy = new DecisionPolicy( 70, 50, 35 );

		$cases = array(
			100 => Action::Block,
			70  => Action::Block,
			69  => Action::Review,
			50  => Action::Review,
			49  => Action::Challenge,
			35  => Action::Challenge,
			34  => Action::Allow,
			0   => Action::Allow,
		);

		foreach ( $cases as $score => $expected ) {
			self::assertSame(
				$expected,
				$policy->decide( $this->score( $score ) )->action(),
				'score ' . $score
			);
		}
	}

	/**
	 * The default thresholds are 70/50/35 and the constructor rejects anything unordered.
	 *
	 * @return void
	 */
	public function test_decision_policy_defaults_and_validation(): void {
		$policy = DecisionPolicy::defaults();

		self::assertSame( Action::Block, $policy->decide( $this->score( 70 ) )->action() );
		self::assertSame( Action::Review, $policy->decide( $this->score( 69 ) )->action() );
		self::assertSame( Action::Review, $policy->decide( $this->score( 50 ) )->action() );
		self::assertSame( Action::Challenge, $policy->decide( $this->score( 49 ) )->action() );
		self::assertSame( Action::Allow, $policy->decide( $this->score( 34 ) )->action() );

		foreach ( array( array( 100, 101, 35 ), array( 70, 50, 51 ), array( -1, 50, 35 ) ) as $bad ) {
			try {
				new DecisionPolicy( $bad[0], $bad[1], $bad[2] );
				self::fail( 'expected InvalidArgumentException for ' . \implode( '/', $bad ) );
			} catch ( InvalidArgumentException $exception ) {
				self::assertSame( 'Thresholds must satisfy 0 <= challenge <= review <= block <= 100.', $exception->getMessage() );
			}
		}
	}

	/**
	 * Severity order is what makes "the harshest verdict wins" work.
	 *
	 * @return void
	 */
	public function test_action_severity_is_ordered(): void {
		self::assertSame( 0, Action::Allow->severity() );
		self::assertSame( 1, Action::Challenge->severity() );
		self::assertSame( 2, Action::Review->severity() );
		self::assertSame( 3, Action::Block->severity() );
		self::assertSame( 'allow', Action::Allow->value );
		self::assertSame( 'block', Action::Block->value );
	}

	/**
	 * Content limits: 8 192 bytes is the cap, and one byte over is truncated back to it.
	 *
	 * @return void
	 */
	public function test_content_cap_is_exact(): void {
		$exact = Content::fromString( \str_repeat( 'a', 8192 ) );

		self::assertSame( 8192, \strlen( $exact->text() ) );
		self::assertSame( 8192, Content::DEFAULT_MAX_BYTES );

		self::assertSame( 8192, \strlen( Content::fromString( \str_repeat( 'a', 8193 ) )->text() ) );
		self::assertSame( 100, \strlen( Content::fromString( \str_repeat( 'a', 100 ), 100 )->text() ) );
		self::assertTrue( Content::fromString( " \n\t " )->isBlank() );
		self::assertSame( 0, Content::fromString( \str_repeat( 'a', 50 ) )->linkCount() );
	}

	/**
	 * Link counting is case-insensitive and counts occurrences, not unique URLs.
	 *
	 * @return void
	 */
	public function test_content_link_counting_is_exact(): void {
		self::assertSame( 1, Content::fromString( 'see http://a.test' )->linkCount() );
		self::assertSame( 2, Content::fromString( 'HTTP://a.test and https://b.test' )->linkCount() );
		self::assertSame( 3, Content::fromString( 'https://a https://a https://a' )->linkCount() );
	}

	/**
	 * Private and reserved ranges used by the SSRF guard, including the tricky ones.
	 *
	 * @return void
	 */
	public function test_ip_private_and_reserved_ranges(): void {
		$private = array( '10.0.0.1', '172.16.0.1', '192.168.1.1', '127.0.0.1', '169.254.169.254', '0.0.0.0', '::1', 'fc00::1', 'fe80::1' );
		$public  = array( '8.8.8.8', '203.0.113.7', '2001:4860:4860::8888' );

		foreach ( $private as $address ) {
			self::assertTrue( IpAddress::fromString( $address )->isPrivate(), $address . ' must be private/reserved' );
		}

		foreach ( $public as $address ) {
			self::assertFalse( IpAddress::fromString( $address )->isPrivate(), $address . ' must be public' );
		}
	}

	/**
	 * The URL guard allows only http(s), blocks metadata hosts, non-standard ports and private IPs.
	 *
	 * @return void
	 */
	public function test_url_guard_rejects_exact_hosts_ports_and_schemes(): void {
		$guard = new UrlGuard();

		self::assertTrue( $guard->check( 'https://updates.example.com/manifest.json' )->isOk() );
		self::assertTrue( $guard->check( 'http://example.com:8080/path' )->isOk() );

		$cases = array(
			'ftp://example.com/x'            => 'http.scheme_not_allowed',
			'file:///etc/passwd'             => 'http.scheme_not_allowed',
			'https://localhost/x'            => 'http.host_blocked',
			'https://instance-data/latest'   => 'http.host_blocked',
			'https://api.internal/x'         => 'http.host_blocked',
			'https://169.254.169.254/latest' => 'http.private_address',
			'https://10.1.2.3/x'             => 'http.private_address',
			'https://example.com:22/x'       => 'http.port_blocked',
			'https://example.com:6379/x'     => 'http.port_blocked',
			'https://example.com:11211/x'    => 'http.port_blocked',
			'https://example.com:5432/x'     => 'http.port_blocked',
			'https://example.com:3306/x'     => 'http.port_blocked',
			'not a url'                      => 'http.invalid_url',
		);

		foreach ( $cases as $url => $expected ) {
			$result = $guard->check( $url );

			self::assertTrue( $result->isErr(), $url . ' must be rejected' );
			self::assertSame( $expected, $result->failure()?->code(), $url );
		}
	}

	/**
	 * DNS results are checked address by address before the first one is used.
	 *
	 * @return void
	 */
	public function test_url_guard_checks_resolved_addresses(): void {
		$guard = new UrlGuard();

		self::assertSame( '93.184.216.34', $guard->checkResolved( array( '93.184.216.34' ) )->unwrap() );
		self::assertSame( 'http.no_address', $guard->checkResolved( array() )->failure()?->code() );
		self::assertSame( 'http.bad_address', $guard->checkResolved( array( 'not-an-ip' ) )->failure()?->code() );
		self::assertSame( 'http.private_address', $guard->checkResolved( array( '127.0.0.1' ) )->failure()?->code() );
		self::assertSame( 'http.private_address', $guard->checkResolved( array( '169.254.169.254' ) )->failure()?->code() );
		self::assertSame( 'http.private_address', $guard->checkResolved( array( 'fe80::1' ) )->failure()?->code() );
		self::assertSame( 'http.private_address', $guard->checkResolved( array( 'fd00::1' ) )->failure()?->code() );
	}

	/**
	 * Keyword weights: 10 per keyword (capped at 40), +20 for ≥6 links, +15 for ≥3, +10 caps, +5 flood.
	 *
	 * @return void
	 */
	public function test_keyword_weights_are_exact(): void {
		$detector = new KeywordDetector();
		$context  = new Context( 'unit', false, 'en', 'req-kw', new FrozenClock() );

		self::assertSame( 10, $this->weight( $detector, $context, 'buy viagra now' ) );
		self::assertSame( 20, $this->weight( $detector, $context, 'viagra casino' ) );

		$links3 = $this->weight( $detector, $context, 'http://a.test http://b.test http://c.test' );
		$links6 = $this->weight( $detector, $context, 'http://a http://b http://c http://d http://e http://f' );

		self::assertSame( 15, $links3 );
		self::assertSame( 20, $links6 );

		$flood = $this->weight( $detector, $context, 'looooooooong repeated characters' );

		self::assertSame( 5, $flood, 'eight identical characters in a row = flooding' );
		self::assertSame( 0, $this->weight( $detector, $context, 'a perfectly normal sentence' ) );

		// The cap: keywords + links + caps + flooding must never exceed maxWeight.
		$capped = $this->weight(
			new KeywordDetector( 12 ),
			$context,
			'VIAGRA CASINO http://a http://b http://c http://d http://e http://f looooooooong'
		);

		self::assertSame( 12, $capped );
	}

	/**
	 * Score with a single detection of the given weight.
	 *
	 * @param int $weight Weight, 0..100.
	 * @return Score
	 */
	private function score( int $weight ): Score {
		if ( $weight <= 0 ) {
			return Score::zero();
		}

		return Score::zero()->add(
			new Detection( DetectorKey::fromString( 'test.policy' ), $weight, Reason::Honeypot )
		);
	}

	/**
	 * Runs the detector and returns the weight it assigned (0 when it stayed silent).
	 *
	 * @param KeywordDetector $detector Detector.
	 * @param Context         $context Context.
	 * @param string          $text Content.
	 * @return int
	 */
	private function weight( KeywordDetector $detector, Context $context, string $text ): int {
		return $detector->inspect( SubmissionBuilder::comment( $text )->build(), $context )->weight();
	}
}
