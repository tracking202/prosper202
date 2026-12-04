# Shared benchmarks

Shared benchmarks let an account compare a tool's figures with businesses of
the same type and region. Nothing is shared until the account switches a tool
on, and the page shows exactly what will be sent before it is sent.

## Where

**Account › Shared Benchmarks** (`202-account/benchmarks.php`). Each account
has its own switches, group and sent log; an admin (the `access_to_settings`
permission) can list every account's sent log with **Show every account**.

## What is sent

Each switched-on tool sends one contribution per half-year (`2026-H1` is
January to June, `2026-H2` July to December, in UTC), summarising the
account's trailing 12 months, with at least 90 days of data. The first
contribution needs a business type and a region, which the account picks;
neither is inferred. A tool adds its own group fields (the kind of traffic,
a price range).

Every figure is rounded to a fixed grid or put in a closed list before it
leaves the install, and a figure that fits none stops the send and names the
field. Names of campaigns, ads, offers or pages, amounts of money, counts of
ads or customers, dates, the currency and the time zone are never sent.

| Tool | Values | Group fields |
|---|---|---|
| `fatigue.wear` (Ad fatigue) | `wear_by_age`: the median weekly change in an ad's conversion rate at 0-13, 14-41 and 42+ days, on a 0.02 grid in [-0.40, 0.20] | `source_type` |
| `payback.lifetime` (Customer payback) | `churn` at months 1, 2-3 and 4-12 on a 0.01 grid in [0, 0.60]; `revenue_kept_12` on a 0.05 grid in [0, 3] | `source_type`, `price_band` (`<50`, `50-200`, `200+`) |

The daily cron sends a half-year's contribution once. It is sent again, with
`replaces: true`, only when the account's group or the rounded values change;
the service counts only the latest. A send the service cannot be reached for
stays queued and the next run posts the same bytes; a queued send whose
half-year closed expires unsent. Every send, its status and the service's
answer are in the sent log (`202_benchmark_sends`).

The preview on the page and the bytes the cron posts come from one place
(`Prosper202\Benchmarks\NextContribution`), so what is shown is what is sent.

## Privacy

The service publishes each benchmark with differential privacy: the page
shows the strength per release (ε) and the number of releases a year that the
service reports, and how much of that each tool has used this year from the
local sent log. The service receives the rounded values in the preview; it
deletes them once the half-year's benchmark is built.

## Delete

**Delete** for one tool, or **Delete everything I shared**, switches the tool
off and asks the service to delete every row it holds from this account. The
answer's counts and receipt are shown and kept in the sent log, and the
tool's own sent-log entries are cleared, except that a closed half-year's
entry stays as a line without its values, since that half-year's benchmark
may have used it and the yearly privacy use counts it. When the service cannot be reached,
the delete is pending, shown as such, and tried again every hour by the cron.
Switching a tool off stops sending and deletes nothing.

Deleting a user (Account › User Management, `DELETE /api/v3/users/{id}`)
queues a delete of every tool for that user's contributor id in the same
transaction, before the user's benchmark rows are purged. The purge keeps
delete rows: each carries the contributor id and the install hash it is sent
under, so the hourly retry sends it with the install's identity until the
service confirms it, and the receipt stays in the sent log. A user that was
switched off rather than deleted sends nothing more; a delete already queued
for it is still sent.

A delete goes with the account's own licence key while the account is
active. The service accepts an install only with the key of the customer it
is bound to, and answers any other with a 403 that names no field. On that
answer the delete is sent again with each other distinct licence key held by
an active account of the install, by user id, and the first accepted answer
decides. When every key is refused the delete stays queued, is tried again
every hour, and is listed for an admin on the sharing page as needing the
licence key the install was registered with; putting that key on an active
account lets it go. Any other refusal (a field the service names) is kept as
refused after one call.

## For developers

- A tool plugs in with a `Prosper202\Benchmarks\Definition` registered in
  `Registry::definitions()`, and a `ContributionSource` that answers its
  window figures, wired with `Registry::wire()`. Until a tool wires one,
  `NullContributionSource` answers nothing and nothing is sent.
- `BenchmarkPriorSource` reads the published benchmark for a tool's prior,
  cached a day.
- The service URL is `BENCHMARKS_API_URL` (`connect.php`, with an
  environment override): https, or http to a loopback address only, with no
  redirects.
- `tests/fixtures/benchmarks-service/router.php` is a local stand-in built
  from the wire contract:
  `BENCHMARKS_STANDIN_DB=/tmp/standin.sqlite php -S 127.0.0.1:8788 tests/fixtures/benchmarks-service/router.php`,
  then `BENCHMARKS_API_URL=http://127.0.0.1:8788/api/v3/benchmarks`.
  `BENCHMARKS_STANDIN_UNBOUND_KEYS` (comma-separated) lists licence keys it
  refuses as bound to another customer.
