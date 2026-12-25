<?php
/**
 * Keys of the settings a policy reads. Adapters persist them; Core only names them.
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

/**
 * Adding a case is additive; renaming one is a migration (docs/PLAN.md S4).
 */
enum SettingKey: string {

	case FailMode           = 'fail_mode';
	case ThresholdBlock     = 'threshold_block';
	case ThresholdReview    = 'threshold_review';
	case ThresholdChallenge = 'threshold_challenge';
	case RemoteTimeoutMs    = 'remote_timeout_ms';
	case ReputationTtl      = 'reputation_ttl';
	case ReputationApiKey   = 'reputation_api_key';
	case RetentionDays      = 'retention_days';
	case TelemetryEnabled   = 'telemetry_enabled';
	case LoginGuard         = 'login_guard';
	case DatasetUpdates     = 'dataset_updates';
	case ThresholdOrderHold = 'threshold_order_hold';
	case DryRun             = 'dry_run';
	case EarlyListDeny      = 'early_list_deny';
	case EarlyFloodMode     = 'early_flood_mode';
	case EarlyFloodLimit    = 'early_flood_limit';
	case EarlyFloodWindow   = 'early_flood_window';
	case EarlyPolicy        = 'early_policy';

	/**
	 * Value used when the setting was never stored.
	 *
	 * @return SettingValue
	 */
	public function defaultValue(): SettingValue {
		return match ( $this ) {
			self::FailMode           => SettingValue::fromString( FailMode::FailOpen->value ),
			self::ThresholdBlock     => SettingValue::fromInt( 70 ),
			self::ThresholdReview    => SettingValue::fromInt( 50 ),
			self::ThresholdChallenge => SettingValue::fromInt( 35 ),
			self::RemoteTimeoutMs    => SettingValue::fromInt( 800 ),
			self::ReputationTtl      => SettingValue::fromInt( 86400 ),
			self::ReputationApiKey   => SettingValue::fromString( '' ),
			self::RetentionDays      => SettingValue::fromInt( 30 ),
			self::TelemetryEnabled   => SettingValue::fromBool( false ),
			// On by default: the readme promises login protection, and a site that installs the
			// plugin and changes nothing must get it.
			self::LoginGuard         => SettingValue::fromBool( true ),
			// Opt-in and off by default (ADR-071): a fresh install must make no request at all.
			self::DatasetUpdates     => SettingValue::fromBool( false ),
			// Orders are held, never failed: a held order is a conversation, a failed one is a lost sale.
			self::ThresholdOrderHold => SettingValue::fromInt( 60 ),
			// Dry run is off by default: a fresh install must protect, not observe (ADR-098).
			self::DryRun             => SettingValue::fromBool( false ),
			// The exact list denies by default (ADR-105, decision B): zero queries, ≈5 µs, and the only
			// addresses it can touch are the ones the signed list already names. A fresh install that
			// protects nothing is the one thing a competitor does better.
			self::EarlyListDeny      => SettingValue::fromBool( true ),
			// Flood counting observes by default (ADR-105, decision B): shared addresses (NAT, CGNAT,
			// agencies, universities) are the false-positive risk, and the owner turns the deny on.
			self::EarlyFloodMode     => SettingValue::fromString( 'log' ),
			// Twenty unsafe requests a minute from one subscriber is already more than a checkout needs
			// and far less than a script sends.
			self::EarlyFloodLimit    => SettingValue::fromInt( 20 ),
			self::EarlyFloodWindow   => SettingValue::fromInt( 60 ),
			// Empty means "no owner policy": the free defaults apply and nothing is parsed (ADR-108).
			self::EarlyPolicy        => SettingValue::fromString( '' ),
		};
	}
}
