# Combining destination strategies and refund corrections

This integration combines PR #658 at `80734b561460ef9ddcef8d22a501b101f35efbeb`
and PR #654 at `43e296bd2352f4706bf03568bf07eba5d0140e00`. The common ancestor is
`0a3dfd49712ba33e6790a4a58ad7a0e33f68ba07`. The December 12 overlap warning is
in #658's PR description under Reviewer and upgrade notes.

## Valuation contract

A ChatGPT Ads strategy uses observed net revenue or margin-based profit. Its
goal events and custom `p202_sale` events bypass the generic expected-refund
rate. This applies to fixed and learned rates, including a zero-day hold.
Conversions before `optimize.since`, and conversions with the strategy off,
retain the ordinary expected-kept valuation introduced by #654.

| Path | Initial value | Later refund handling |
| --- | --- | --- |
| ChatGPT Ads with a strategy in force | Strategy decision's net revenue or margin-based profit | No correction adapter in these PRs |
| Ordinary ChatGPT Ads, Meta, TikTok, LinkedIn | Current net revenue times one minus the refund rate | No correction adapter in these PRs |
| Google Ads | Current net revenue | Absolute order restatement or retraction |
| GA4 | Original gross revenue | Each actual refund as a separate refund event |

A fully refunded sale is withheld before its initial delivery for every
destination. A correction for a sale that was never delivered is cancelled.

`RefundRate` estimates the account's total lifetime refund share, using
mature sales and a backtest. It does not estimate future refunds conditional
on surviving a hold, the refunds already deducted, or the qualifying cohort.
Combining observed netting with a calibrated residual-risk adjustment could
be valid, but these PRs do not provide that estimator. Applying the existing
account-wide rate to strategy events would be an additional product policy.

## Queue order and invariants

1. Apply the existing ownership, deletion, replacement, campaign, consent,
   privacy, click-match and recorded-currency checks.
2. Resolve the strategy only for ChatGPT Ads and only when it is in force for
   the conversion's timestamp. Hold until `conv_time + hold_days * 86400`.
   The hold leaves the delivery pending and does not consume retry attempts.
3. Qualify against actual net revenue, actual refunded share, customer
   history and net revenue times the applicable margin. A refunded share
   equal to the configured maximum excludes the goal. Monetary minimums
   are compared only in the account currency.
4. A qualifying sale uses the configured goal event. Another counted sale
   becomes `p202_sale`, or is withheld when `others=withhold`. A full refund
   produces neither event.
5. Keep the strategy decision's net amount separate from its emitted
   amount. `OpenAiAdsDestination::body()` uses `Decision::amount`; simply
   discounting `ConversionFacts::value` would not change a strategy payload.
6. Preserve #654's already-sent event-ID and replacement protections. A
   Google replacement may produce a `Correction`, which `deliver()` routes
   through correction dispatch before ordinary conversion dispatch.
7. Immediately before transport, compare the current ledger net and currency
   against the prepared ledger snapshot, under the existing click/consent
   locks. Never compare the ledger against profit, discounted revenue, or
   GA4's gross payload. A changed snapshot waits until `now + 1` for a fresh
   preparation without consuming an attempt.

GA4 previously opted out of the final sale-value comparison. This integration
requires that comparison for all initial conversions, so a full refund or
deletion committed during DNS resolution cannot leave a stale purchase in
the outbound request. A partial refund causes a rebuild; GA4 still receives
gross purchase revenue followed by its refund.

Historical strategy previews use refunds recorded by the end of each sale's
hold. A delayed live dispatch uses all refunds currently recorded. The
integration reuses `Decision::net`, avoiding a second present-day net lookup
that would introduce hindsight into historical previews. This is a refund
cutoff replay, not a complete historical snapshot of every setting or row.

Correction rows remain separate from strategy qualification. Google
restatements rebuild current order value, retain #654's 24-hour wait and
54-day limit, and cancel superseded or already-covered corrections. GA4
refunds retain the original transaction identity and go once. These are the
adapters' implemented rules; this note does not revalidate platform APIs.

## Numerical example

Assume a USD 100 sale, a USD 20 refund during a three-day hold, 40% margin,
minimum revenue USD 75, minimum profit USD 30, refund threshold 50%, and a
generic refund rate of 10%. The customer otherwise qualifies.

Net revenue is USD 80; margin-based profit is USD 32; refunded share is 20%.
Both minimums pass. The strategy sends USD 80 in revenue mode or USD 32 in
profit mode. An ordinary noncorrecting destination sends USD 72. Google
initially receives USD 80; GA4 receives USD 100 and a USD 20 refund.

Applying the generic rate before qualification would instead compare USD 72
and USD 28.80, changing both minimum outcomes. Applying it after qualification
would report USD 28.80 for an event qualified against USD 30 profit. Either
would require a different documented policy. Validating USD 32 or USD 72
against the USD 80 ledger would cause repeated rebuilds despite no mutation.

## Focused integration coverage

`tests/Destinations/OpenAiStrategyIntegrationTest.php` adds eight cases:

- Goal/custom events crossed with revenue/profit, fixed 10% rate, monetary
  thresholds, exact 50% refund boundary, and delivery-summary consistency.
- Accepted learned rate bypass for strategy profit, with an ordinary
  destination as a positive control for expected-kept revenue.
- Exact hold boundary, unchanged retry budget, original event timestamp,
  and repeated-worker deduplication.
- Disabled and pre-activation strategy behavior, including preservation of
  the refund-rate setting when a strategy is updated.
- Full-refund suppression for both policies for other sales; no ChatGPT
  correction rows.
- Historical hold-cutoff preview versus delayed live dispatch after a full
  refund.
- A real second database connection recording a refund during DNS
  resolution, forcing a rebuild that changes a goal into a custom event.
- Missing margin in profit mode: amount omitted for both goal and custom.

`tests/Destinations/DestinationsIntegrationTest.php` adds two GA4 cases:

- Full refund during DNS resolution: no purchase leaves; the rebuilt sale is
  withheld and the unsent correction is cancelled.
- Partial refund during DNS resolution: rebuild, then one gross USD 19.90
  purchase and one USD 4.90 refund, followed by no duplicate delivery.

Retain #654's existing Google latest-restatement, full-retraction,
replacement, timing and duplicate tests, plus its GA4 and refund-rate tests.

Run each focused suite separately with PHP 8.3+, Composer dependencies and a
fresh scratch database configured through `P202_TEST_DB_*`:

```bash
vendor/bin/phpunit -c phpunit.ci.xml tests/Destinations/OpenAiStrategyIntegrationTest.php
vendor/bin/phpunit -c phpunit.ci.xml tests/Destinations/DestinationsIntegrationTest.php
vendor/bin/phpunit -c phpunit.ci.xml tests/Destinations/GoogleAdsIntegrationTest.php
vendor/bin/phpunit -c phpunit.ci.xml tests/Destinations/RefundRateIntegrationTest.php
```

## Product decisions still requiring agreement

- Confirm this strategy exemption, including explicitly configured rates,
  custom fallback events and zero-day holds. It is the implementation's
  proposed contract, not a platform requirement.
- Decide whether a future residual-refund model should change qualification,
  emitted values, target-CPA calculations, or all three. Its training cohort
  and prediction horizon must match the decision it informs.
- Confirm the meaning of profit: net revenue times margin, before ad spend
  and without a separate model of nonrecoverable refund costs.
- Decide whether profit mode without a known margin should continue sending
  an otherwise-qualified event with no amount. That existing behavior is
  preserved and tested; a profit minimum instead excludes it.
- Review browser/server custom-event valuation. #658's browser pixel can
  emit `p202_sale` immediately with gross payout, while a later server event
  uses net revenue or profit. The effect depends on platform deduplication;
  the queue change alone does not establish which value the platform keeps.
- Confirm new-customer semantics: unknown identity is allowed, and an earlier
  mapped conversion can disqualify a customer even if that earlier conversion
  was never delivered as a qualified goal.
- Retain the distinction between historical refund cutoffs and live dispatch;
  late refunds after a ChatGPT delivery remain uncorrected by these adapters.

## Validation limits

The combined implementation and tests received independent source review.
The local workspace has no PHP, PHPUnit, Composer, usable Go toolchain, or
MySQL/MariaDB runtime. Dependency installation is blocked by network policy.
PHP syntax, unit, integration, schema and live platform checks were not run.
The new tests are test implementations awaiting execution, not evidence of a
passing database run. Check the accompanying verification output before
treating this branch as ready to merge.

The verification ladder reported:

```text
Scope report
------------
  go         SKIP  no working go found; the one on PATH (/usr/bin/go) answers `go env` with nothing, and no fallback replied either
  golangci   SKIP  no working go found; the one on PATH (/usr/bin/go) answers `go env` with nothing, and no fallback replied either
  openapi    PASS
  patterns   PASS
  phpcs      SKIP  no vendor/bin/phpcs and no phpcs on PATH
  phpstan    SKIP  no vendor/bin/phpstan and no phpstan.phar (see references/sandbox-recovery.md)
  schema     SKIP  phpunit unavailable
  syntax     SKIP  php not on PATH
  unit       SKIP  no vendor/bin/phpunit and no phpunit-9.phar (see references/sandbox-recovery.md)
```

OpenAPI validation covered 315 paths and found no repeated keys. Pattern
checks ran without PHPStan. `git diff --check` and the conflict-marker scan
were clean. Integration, live-instance, agent and real-platform checks were
not run.
