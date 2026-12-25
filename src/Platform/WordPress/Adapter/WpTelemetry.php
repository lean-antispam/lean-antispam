<?php
/**
 * WordPress telemetry: local counters, opt-in, nothing transmitted.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Adapter;

use AntiSpam\Core\Contract\SettingsRepositoryInterface;
use AntiSpam\Core\Contract\TelemetryInterface;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\TelemetryEvent;

/**
 * Records **counts only**, in one non-autoloaded option, and only when the owner opted in.
 *
 * There is no collector and no endpoint in this version: the numbers exist so the owner can see
 * exactly what a future opt-in upload would consist of, and `SettingsPage` deletes them the moment
 * the option is switched off (ADR-059).
 */
final class WpTelemetry implements TelemetryInterface {

	/**
	 * Option holding the counters.
	 */
	public const OPTION = 'antispam_telemetry';

	/**
	 * Key under which the per-event counters live inside the option.
	 */
	private const COUNTS = 'counts';

	/**
	 * Builds the recorder.
	 *
	 * @param SettingsRepositoryInterface $settings Settings port (holds the opt-in flag).
	 */
	public function __construct( private readonly SettingsRepositoryInterface $settings ) {
	}

	/**
	 * Whether the site owner opted in. Off by default (SettingKey::TelemetryEnabled).
	 *
	 * @return bool
	 */
	public function isEnabled(): bool {
		return $this->settings->get( SettingKey::TelemetryEnabled )->asBool();
	}

	/**
	 * Bumps one counter. Returns immediately when the site owner has not opted in.
	 *
	 * @param TelemetryEvent $event Event to record.
	 * @return void
	 */
	public function record( TelemetryEvent $event ): void {
		if ( ! $this->isEnabled() ) {
			return;
		}

		$counts = $this->counters();
		$name   = $event->name()->value;

		$counts[ $name ] = ( $counts[ $name ] ?? 0 ) + 1;

		\update_option(
			self::OPTION,
			array( self::COUNTS => $counts ),
			false
		);
	}

	/**
	 * Counters recorded so far, keyed by event name.
	 *
	 * @return array<string,int>
	 */
	public function counters(): array {
		$stored = \get_option( self::OPTION, array() );
		$data   = \is_array( $stored ) ? $stored : array();
		$raw    = $data[ self::COUNTS ] ?? array();
		$counts = array();

		if ( ! \is_array( $raw ) ) {
			return $counts;
		}

		foreach ( $raw as $name => $count ) {
			if ( \is_string( $name ) && \is_int( $count ) && $count >= 0 ) {
				$counts[ $name ] = $count;
			}
		}

		return $counts;
	}

	/**
	 * Deletes everything recorded. Called when the owner opts out, and on uninstall.
	 *
	 * @return void
	 */
	public static function clear(): void {
		\delete_option( self::OPTION );
	}
}
