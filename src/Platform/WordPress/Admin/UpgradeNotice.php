<?php
/**
 * One reminder about the paid add-on, shown once per release line — and never in a build that
 * already sells it (ADR-238, ADR-062).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Admin;

use AntiSpam\Core\Contract\TranslatorInterface;
use AntiSpam\Platform\WordPress\Cli\DecisionLogReaderInterface;
use AntiSpam\Platform\WordPress\Installer;
use AntiSpam\Platform\WordPress\Support\Brand;
use AntiSpam\Platform\WordPress\Support\Edition;
use AntiSpam\Shared\SystemClock;
use Psr\Clock\ClockInterface;

/**
 * Renders into the settings screen's own slot (`SettingsPage::STATUS_SECTION_HOOK`) — no
 * `admin_notices`, so nothing appears on the dashboard or `plugins.php`.
 *
 * It unlocks nothing and switches nothing off: the free plugin's detection, log and retention are
 * identical with or without it (ADR-062). The state is one non-autoloaded option, and the only write
 * is the first `shown_at` stamp — never on every request (REASONIX.md).
 */
final class UpgradeNotice {

	/**
	 * Option holding the notice state: `array( 'dismissed' => '1.3', 'shown_at' => 1767225600 )`.
	 */
	public const OPTION = 'antispam_upgrade_notice';

	/**
	 * How old an install must be before a quiet site is told about the add-on.
	 */
	public const MIN_DAYS = 7;

	/**
	 * How many decisions in thirty days make a site "already getting value".
	 */
	public const MIN_EVENTS = 100;

	/**
	 * Hook priority: after the status table (`StatusSection` at 5), above the form.
	 */
	public const PRIORITY = 20;

	/**
	 * Window for the decision count, in days — the same thirty the screen and the CLI report.
	 */
	private const WINDOW = 30;

	/**
	 * Whether this request already stamped the option.
	 *
	 * @var bool
	 */
	private bool $stamped = false;

	/**
	 * Builds the notice.
	 *
	 * @param DecisionLogReaderInterface $log Decision log reader, for the thirty-day count.
	 * @param TranslatorInterface        $translator Translations.
	 * @param ClockInterface             $clock Injected clock.
	 */
	public function __construct(
		private readonly DecisionLogReaderInterface $log,
		private readonly TranslatorInterface $translator,
		private readonly ClockInterface $clock = new SystemClock()
	) {
	}

	/**
	 * Attaches the render slot.
	 *
	 * @return void
	 */
	public function register(): void {
		\add_action( 'antispam_settings_status_section', array( $this, 'render' ), self::PRIORITY, 0 );
	}

	/**
	 * Release line the notice belongs to: `MAJOR.MINOR` from the plugin version, so patch releases
	 * stay quiet and a new line may say it once more.
	 *
	 * @return string
	 */
	public static function generation(): string {
		$version = Installer::installedVersion();
		$parts   = \explode( '.', $version );

		return \implode( '.', \array_slice( $parts, 0, 2 ) );
	}

	/**
	 * Whether the notice is due, given this site's numbers.
	 *
	 * Two independent reasons to show it: the site already refused enough submissions, or it simply
	 * has been running long enough. Both, not either-and — a quiet old site and a busy new one are
	 * both worth one line.
	 *
	 * @param int      $events      Decisions recorded in the last thirty days.
	 * @param int|null $installedAt Installation timestamp, null when unknown.
	 * @return bool
	 */
	public function shouldShow( int $events, ?int $installedAt ): bool {
		if ( self::generation() === $this->dismissed() ) {
			return false;
		}

		if ( $events >= self::MIN_EVENTS ) {
			return true;
		}

		if ( null === $installedAt ) {
			return false;
		}

		return ( $this->clock->now()->getTimestamp() - $installedAt ) > self::MIN_DAYS * \DAY_IN_SECONDS;
	}

	/**
	 * Prints the block when it is due — capability, own screen, free build, value, not dismissed.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! \current_user_can( 'manage_options' ) || ! $this->onOwnScreen() || Edition::hasPaidFeatures() ) {
			return;
		}

		$events = \array_sum( $this->log->analytics( self::WINDOW )['actions'] );

		if ( ! $this->shouldShow( $events, $this->installedAt() ) ) {
			return;
		}

		echo '<div class="notice notice-info inline" role="status">';
		echo '<h2>' . \esc_html( $this->translator->t( 'upgrade.title' ) ) . '</h2>';
		echo '<p>' . \esc_html( $this->translator->t( 'upgrade.what', array( 'count' => $events ) ) ) . '</p>';
		echo '<p><a href="' . \esc_url( $this->url() ) . '" target="_blank" rel="noopener noreferrer">';
		echo \esc_html( $this->translator->t( 'upgrade.link' ) ) . '</a></p>';
		echo '<form method="post" action="' . \esc_url( \admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . \esc_attr( UpgradeDismissHandler::ACTION ) . '" />';
		\wp_nonce_field( UpgradeDismissHandler::NONCE, UpgradeDismissHandler::NONCE_FIELD );
		echo '<button type="submit" class="button">' . \esc_html( $this->translator->t( 'upgrade.dismiss' ) ) . '</button>';
		echo '</form></div>';

		$this->stampShown();
	}

	/**
	 * Where the link points: the constant by default, replaceable through `antispam_upgrade_url`.
	 *
	 * @return string
	 */
	private function url(): string {
		return (string) \apply_filters( 'antispam_upgrade_url', Brand::PRICING_URL );
	}

	/**
	 * Whether this is one of the plugin's own screens.
	 *
	 * @return bool
	 */
	private function onOwnScreen(): bool {
		if ( ! \function_exists( 'get_current_screen' ) ) {
			return false;
		}

		$screen = \get_current_screen();

		if ( ! \is_object( $screen ) ) {
			return false;
		}

		return \str_contains( $screen->id, 'antispam' );
	}

	/**
	 * Installation timestamp, or null when the site predates the option.
	 *
	 * @return int|null
	 */
	private function installedAt(): ?int {
		$stored = \get_option( Installer::INSTALLED_OPTION, '' );

		return \is_numeric( $stored ) ? (int) $stored : null;
	}

	/**
	 * Release line the user dismissed, or an empty string.
	 *
	 * @return string
	 */
	private function dismissed(): string {
		$state = \get_option( self::OPTION, array() );

		return \is_array( $state ) && isset( $state['dismissed'] ) && \is_scalar( $state['dismissed'] )
			? (string) $state['dismissed']
			: '';
	}

	/**
	 * Records the first show — once per release line, and once per request even if the slot renders
	 * twice (`no update_option() on every request`).
	 *
	 * @return void
	 */
	private function stampShown(): void {
		if ( $this->stamped ) {
			return;
		}

		$state = \get_option( self::OPTION, array() );
		$state = \is_array( $state ) ? $state : array();

		if ( isset( $state['shown_at'] ) && \is_scalar( $state['shown_at'] ) && '' !== (string) $state['shown_at'] ) {
			return;
		}

		$state['shown_at'] = $this->clock->now()->getTimestamp();
		$this->stamped     = true;

		\update_option( self::OPTION, $state, false );
	}
}
