# Dataset licenses

Every bundled dataset must be listed here **before** it is committed (`bin/hash-dataset.php`
refuses to run otherwise). One row per file; the license must permit redistribution inside a
GPL-2.0-or-later plugin, including commercial use.

| File | Source | License | Redistribution | Attribution | Notes |
| --- | --- | --- | --- | --- | --- |
| `disposable-domains.json` | [FGRibreau/mailchecker](https://github.com/FGRibreau/mailchecker) `list.txt` | MIT | yes | required — text in `licenses/mailchecker-MIT.txt` | 57 702 domains, deduplicated and lowercased; only the domain itself is stored |
| `tor-exit-nodes.json` | [Tor bulk exit list](https://check.torproject.org/torbulkexitlist) | public data (Tor Project) | yes | not required, credited here | 1 320 exit addresses; refreshed manually, pinned by `manifest.json` |

Bundled license texts live in `datasets/licenses/`.

## Why `disposable-domains` is not the biggest list available

`disposable-email-domains/disposable-email-domains` (~10 800 entries, actively maintained) has
**no license file** — SPDX reports `NOASSERTION`. Unlicensed data cannot be redistributed inside a
paid plugin, so it is deliberately not bundled. `FGRibreau/mailchecker` is MIT, larger, and
carries the same signal.

## Rejected sources (do not add)

| Source | Why rejected |
| --- | --- |
| `disposable-email-domains/disposable-email-domains` | no license file (`NOASSERTION`) — redistribution unclear |
| `martenson/disposable-email-domains` | no license file (`NOASSERTION`) |
| Stop Forum Spam bulk data | "non-commercial" in its usage terms — incompatible with a paid tier |
| VirusTotal free API data | non-commercial-only API terms |
| ip-api.com dumps | non-commercial + HTTP-only terms |
| MaxMind GeoLite2 `.mmdb` | EULA forbids bundling/redistributing the database |
| Spamhaus commercial feeds | require a paid data-access subscription |

## Adding a dataset — checklist

1. License permits redistribution **and** commercial use; copy the license text into `licenses/`.
2. No personal data: only domains, ranges, addresses of infrastructure, signatures.
3. Normalise (lowercase, dedupe, sort) so the hash is stable across regenerations.
4. Schema: `{"schema":1,"dataset":"…","generated":"…","source":"…","license":"…","count":N,"entries":[…]}`.
5. `composer dataset:hash` → commit the data file **and** `manifest.json` together.
