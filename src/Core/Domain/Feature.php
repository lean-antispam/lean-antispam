<?php
/**
 * Optional capabilities a paid plan unlocks. Detection itself is never in this list.
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

/**
 * Free ships everything 1.2 already does — WordPress.org requires a free version that works, and
 * taking existing behaviour away from existing users is the fastest route to one-star reviews
 * (ADR-062). A case may only be added together with its `PlanMatrix` row and its gate; anything that
 * would switch protection off does not belong here at all.
 */
enum Feature: string {

	case CustomLists            = 'custom_lists';
	case LogAnalytics           = 'log_analytics';
	case PowChallenge           = 'pow_challenge';
	case WooOrderScoring        = 'woo_order_scoring';
	case LogRetentionExtended   = 'log_retention_extended';
	case SuppressionWorkflow    = 'suppression_workflow';
	case PriorityDatasetRefresh = 'priority_dataset_refresh';
	case RepeatOffenderLedger   = 'repeat_offender_ledger';
	case ContentHashBlocklist   = 'content_hash_blocklist';
	case PolicyExportImport     = 'policy_export_import';
	case BulkCleanup            = 'bulk_cleanup';
	case EmailAudit             = 'email_audit';
	case EarlyTuning            = 'early_tuning';
	case TrustedAuthorBadge     = 'trusted_author_badge';
}
