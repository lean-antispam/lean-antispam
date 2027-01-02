<?php
/**
 * Machine-readable reasons attached to a decision (never translated, never PII).
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

/**
 * Reason codes are part of the public API: renaming one is a breaking change (ADR-009).
 * `trusted_user` is the site's own moderator (ADR-097); `trusted_author` is an author the site
 * already approved twice, published without a moderator (ADR-244).
 */
enum Reason: string {

	case Honeypot           = 'honeypot';
	case TooFast            = 'too_fast';
	case DisposableEmail    = 'disposable_email';
	case EmailDomainMissing = 'email_domain_missing';
	case RoleMailbox        = 'role_mailbox';
	case TorExit            = 'tor_exit';
	case DatacenterAsn      = 'datacenter_asn';
	case RateLimited        = 'rate_limited';
	case KeywordScore       = 'keyword_score';
	case CustomList         = 'custom_list';
	case OrderScoring       = 'order_scoring';
	case Reputation         = 'reputation';
	case Suppressed         = 'suppressed';
	case ProviderDegraded   = 'provider_degraded';
	case BudgetExceeded     = 'budget_exceeded';
	case NotSuppressed      = 'not_suppressed';
	case RepeatOffender     = 'repeat_offender';
	case CampaignHash       = 'campaign_hash';
	case TrustedUser        = 'trusted_user';
	case TrustedAuthor      = 'trusted_author';
	case EarlyFlood         = 'early_flood';
	case EarlyListed        = 'early_listed';
	case EarlyOwnerRule     = 'early_owner_rule';
}
