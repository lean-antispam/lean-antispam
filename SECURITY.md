# Security

Thank you for looking at the code. This file is about **vulnerabilities**, not about spam-filter
quality: false positives, "why was this blocked" and configuration questions are ordinary support
requests.

## How to report

**Privately, not in a public issue:** <https://github.com/lean-antispam/lean-antispam/security/advisories/new>
(GitHub → Security → Report a vulnerability). It is GitHub's free private channel: only the
maintainer and you can see it.

What helps most: the plugin and WordPress version, the install type (single/multisite), reproduction
steps and — if you have one — a proof of concept. Please do **not** attach real visitor addresses,
IPs or log files containing personal data: this product's whole promise is that it does not store
them.

## Timelines

| Stage | Deadline |
| --- | --- |
| Acknowledgement that the report was received | ≤ 3 business days |
| First assessment (vulnerable / not vulnerable) | ≤ 10 business days |
| Fix in a release | critical — as soon as possible; the rest — in the next scheduled release |

The project is a solo effort with no bounties: we promise speed and honesty, not a reward.

## In scope

- Any path where visitor input reaches a query, a file, a template or a log **without** escaping, a
  prepared statement or a capability check.
- Bypassing `nonce` / `current_user_can()` on a state change (settings, lists, suppressions, export).
- Bypassing the anti-SSRF guard (`Core\Support\UrlGuard`) or the dataset update channel: URL
  substitution, a missing sha256/signature check, writing a file outside `datasets/`.
- Personal data leaks: an unhashed subject in logs, a plaintext IP, an export that carries more than
  aggregates.
- Bypassing the licence gates towards **expanding** rights (for example, `PlanMatrix` accepting a
  forged state). Reminder: under the GPL a nulled copy is not a vulnerability, it is behaviour the
  licence allows.
- Supply chain: a substituted artifact, a signature that is not verified, a secret in the repository.

## Out of scope

- Detection quality (false positive/negative) — that is a product bug, an ordinary issue.
- Dataset licensing and copyright questions.
- Attacks that require administrator rights that were already granted, or direct database access.
- "The plugin does not block all spam" — by design the site decides, not the vendor.

## Process rules (what we commit to doing ourselves)

- Release artifacts are **signed** (Ed25519); `.sig` and `SHA256SUMS` are published next to the zip.
- GitHub Actions are pinned by **commit SHA**, not by tag (`.github/workflows/`), and every job has
  `permissions: contents: read`.
- `pull_request_target` is **not used** in this repository — it is the classic secret-leak path; pull
  requests are built without access to secrets.
- Secrets are never committed: `.gitignore` covers keys and signatures, and gitleaks checks every
  pull request.
- The release signing private key lives only in a CI secret, never on a laptop.
