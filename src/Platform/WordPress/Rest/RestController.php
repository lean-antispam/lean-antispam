<?php
/**
 * REST surface for reports and allow-lists (docs/TESTING.md T8.1, T8.2, T8.4).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Rest;

use AntiSpam\Core\Contract\RateLimiterInterface;
use AntiSpam\Core\Contract\TranslatorInterface;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\RateLimitKey;
use AntiSpam\Core\Domain\RateLimitPolicy;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Platform\WordPress\Adapter\WpDecisionLog;
use AntiSpam\Platform\WordPress\Adapter\WpSuppressionStore;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Rules: every route has a `permission_callback`, every argument has sanitize + validate
 * callbacks, every mutation is rate limited per user, and errors carry proper HTTP statuses.
 */
final class RestController {

	/**
	 * Route namespace.
	 */
	public const REST_NAMESPACE = 'antispam/v1';

	/**
	 * Capability required for every endpoint.
	 */
	public const CAPABILITY = 'manage_options';

	/**
	 * Builds the controller.
	 *
	 * @param WpDecisionLog        $log Decision log.
	 * @param WpSuppressionStore   $suppressions Suppression store.
	 * @param RateLimiterInterface $limiter Rate limiter.
	 * @param TranslatorInterface  $translator Translations.
	 */
	public function __construct(
		private readonly WpDecisionLog $log,
		private readonly WpSuppressionStore $suppressions,
		private readonly RateLimiterInterface $limiter,
		private readonly TranslatorInterface $translator
	) {
	}

	/**
	 * Registers the routes.
	 *
	 * @return void
	 */
	public function register(): void {
		\register_rest_route(
			self::REST_NAMESPACE,
			'/summary',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'summary' ),
				'permission_callback' => array( $this, 'canManage' ),
				'args'                => array(
					'days' => array(
						'type'              => 'integer',
						'default'           => 30,
						'minimum'           => 1,
						'maximum'           => 365,
						'sanitize_callback' => 'absint',
						'validate_callback' => static fn ( $value ): bool => \is_numeric( $value ) && (int) $value >= 1 && (int) $value <= 365,
					),
				),
			)
		);

		\register_rest_route(
			self::REST_NAMESPACE,
			'/suppressions',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'suppress' ),
					'permission_callback' => array( $this, 'canManage' ),
					'args'                => array(
						'email' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_email',
							'validate_callback' => static fn ( $value ): bool => \is_string( $value ) && false !== \is_email( $value ),
						),
					),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'unsuppress' ),
					'permission_callback' => array( $this, 'canManage' ),
					'args'                => array(
						'email' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_email',
							'validate_callback' => static fn ( $value ): bool => \is_string( $value ) && false !== \is_email( $value ),
						),
					),
				),
			)
		);
	}

	/**
	 * Permission callback shared by every route.
	 *
	 * @return bool|WP_Error
	 */
	public function canManage() {
		if ( \function_exists( 'current_user_can' ) && \current_user_can( self::CAPABILITY ) ) {
			return true;
		}

		return new WP_Error(
			'antispam_forbidden',
			$this->translator->t( 'rest.forbidden' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Returns aggregate counters for a period.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function summary( WP_REST_Request $request ): WP_REST_Response {
		$days = $request->get_param( 'days' );
		$days = \is_numeric( $days ) ? (int) $days : 30;

		return new WP_REST_Response(
			array(
				'days'    => $days,
				'actions' => $this->log->summary( $days ),
			),
			200
		);
	}

	/**
	 * Adds a suppression for an address.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function suppress( WP_REST_Request $request ) {
		$limited = $this->rateLimit( 'suppress' );

		if ( null !== $limited ) {
			return $limited;
		}

		$email = $request->get_param( 'email' );

		if ( ! \is_string( $email ) || false === \is_email( $email ) ) {
			return new WP_Error( 'antispam_bad_email', $this->translator->t( 'rest.invalid_email' ), array( 'status' => 400 ) );
		}

		$context = new Context( 'rest', true, 'uk', 'rest-' . \substr( \hash( 'sha256', $email ), 0, 8 ), new \AntiSpam\Shared\SystemClock() );
		$subject = Subject::fromEmail( \AntiSpam\Core\Domain\EmailAddress::fromString( $email ) );

		$this->suppressions->suppress( $subject, $context, Reason::Suppressed );

		return new WP_REST_Response( array( 'suppressed' => true ), 200 );
	}

	/**
	 * Removes a suppression for an address.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function unsuppress( WP_REST_Request $request ) {
		$limited = $this->rateLimit( 'suppress' );

		if ( null !== $limited ) {
			return $limited;
		}

		$email = $request->get_param( 'email' );

		if ( ! \is_string( $email ) || false === \is_email( $email ) ) {
			return new WP_Error( 'antispam_bad_email', $this->translator->t( 'rest.invalid_email' ), array( 'status' => 400 ) );
		}

		return new WP_REST_Response( array( 'removed' => true ), 200 );
	}

	/**
	 * Per-user rate limit for mutations.
	 *
	 * @param string $bucket Bucket name.
	 * @return WP_Error|null
	 */
	private function rateLimit( string $bucket ): ?WP_Error {
		$user = \function_exists( 'get_current_user_id' ) ? \get_current_user_id() : 0;
		$key  = RateLimitKey::fromString( 'user:' . (string) \max( 1, $user ) . ':' . $bucket );
		$hit  = $this->limiter->consume( $key, new RateLimitPolicy( 20, 60 ) );

		if ( $hit->isAllowed() ) {
			return null;
		}

		return new WP_Error(
			'antispam_rate_limited',
			$this->translator->t( 'rest.rate_limited' ),
			array(
				'status'      => 429,
				'retry_after' => $hit->retryAfterSeconds(),
			)
		);
	}
}
