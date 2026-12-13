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
| `payback.lifetime` (Customer payback) | `churn` at months 1, 2-3 and 4-12 on a 0.01 grid in [0, 0.60]; `revenue_kept_12` on a 0.05 grid in [0, 3] | `source_type`, `price_band` (`<50`, `50-200`, `200+`) |
| `fatigue.wear` (Ad fatigue, defined but not offered) | `wear_by_age`: the median weekly change in an ad's conversion rate at 0-13, 14-41 and 42+ days, on a 0.02 grid in [-0.40, 0.20] | `source_type` |

`fatigue.wear` has no source on the install, so the page offers no switch for
it and nothing is sent.

### Kinds of traffic

`source_type` is the kind of traffic most of the tool's figures came from.
The account says what each traffic source is under **Kinds of traffic** on
the same page (search, social, native, display, video or other); nothing is
guessed from a source's name. A source left unpicked holds the answer only
when it could change it: the contribution waits, and the page names that
source.

### Customer payback's figures

`payback.lifetime` counts the account's monthly subscriptions: of the
renewals that came due in the last 12 months, the share whose subscriber
left at that renewal, by band (the first renewal, renewals 2-3 and 4-12; a
band with too few renewals due is left out), and `revenue_kept_12`, the
twelfth month's revenue over the first month's for the start months that
reached it. `price_band` is the mean monthly payment per paying customer.

When payback sharing is on, each refit of the payback model also reads the
benchmark of the account's cell (or the wider group the service falls back
to) and the model's notes (page, API `learning.shared_benchmark`, CLI) show
its median churn of each band. These benchmark medians are shown for
comparison; they are not blended into the account's churn forecast.

The daily cron sends a half-year's contribution once. It is sent again, with
`replaces: true`, only when the account's group or the rounded values change;
the service counts only the latest. A send the service cannot be reached for
stays queued and the next run posts the same bytes; a queued send whose
half-year closed expires unsent. Every send, its status and the service's
answer are in the sent log (`202_benchmark_sends`).

The preview shows the same data that the daily job will send.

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

## When the service refuses the key or the install

A contribution, a delete or a read goes with the account's own licence key
while the account is active. The service's authentication says why it
refuses in the answer's `code`, which is all the install reads (never the
words):

| code | status | what the install does |
|---|---|---|
| `install_bound_elsewhere` | 403 | a delete or read: sends it again with the install's next licence key; a contribution: keeps it queued |
| `key_invalid` | 401 | as `install_bound_elsewhere` |
| `install_blocked` | 403 | keeps it queued and shows the admin |
| `install_hash_invalid` | 401 | keeps it queued and shows the admin |
| `auth_unavailable` | 503 | keeps it queued, like an unreachable service |

A contribution goes only under its own account's licence key: under another
customer's key it would count toward that customer's vote and privacy
budget. When that key is refused, the contribution stays queued, never sent
and never refused, and the account and the admin are shown that it waits for
the account's licence key to be accepted. A delete or a read moves on to the
install's next keys, each other distinct licence key held by an active
account of the install, by user id; the first answer that is not a key
refusal decides. A delete under any accepted key is safe, since the service
deletes by install and contributor id. When every key is refused, the delete
stays queued as needing the licence key the install was registered with.
Every row waiting on the install is listed for an admin at the top of the
sharing page, with what to do: put that licence key on an active account, or
contact Prosper202 support about a blocked install or its install hash. Such
rows are tried again on every run (deletes hourly, contributions daily) and
are never marked sent or refused. A service from before the codes refused a
key with a 403 that names neither a code nor a field; that is still read as
a key refusal by a contribution or delete. A read moves on only on a
code, because /read answers such a 403 of its own (contribute to read), and
a refusal of the key or the install is never kept as a read's answer. Any
other refusal (one that names a field, or a code about the request's body)
is kept as refused after one call.

## Service configuration

The service URL is `BENCHMARKS_API_URL`, with an environment override. It
requires HTTPS, or HTTP to a loopback address, and does not follow redirects.

## Contribution acknowledgements and read caching

The receiver acknowledges a contribution with HTTP 200 and
`ok`, `status`, `tool`, `version`, `period`, and `sha256`. Its status is
`stored`, `already_stored`, or `replaced`. It does not return a contribution
`receipt_id`. Prosper202 accepts that response and records its
status with a null receipt and null answer; the remote SHA-256 is not stored
as a local receipt. The SHA-256 covers the receiver's canonical JSON of
`group` and `values`, not the complete request or the local payload bytes.

Deletion has a separate acknowledgement: a 32-character lowercase hex
`receipt_id`, integer counts in `deleted`, and the `published` sentence.
A single-tool deletion names only that tool in `deleted`. Repeating a
completed deletion returns zero counts and a fresh receipt. The local send
row stores the receipt in `receipt_id` and the counts and sentence in
`answer`.

Prosper202 validates successful benchmark and privacy responses
before caching them. It applies the same check when reading an existing
cache entry, so malformed responses cached by an older installation are
fetched again. Ordinary uncoded read 403 and 404 responses still remain
cached for one day; authentication failures and malformed successful
responses do not.
