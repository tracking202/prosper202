# Shared benchmarks

> Not available yet. The benchmarks service is not live, so the page is hidden and nothing is sent or read. `P202_OPEN_FEATURES=shared-benchmarks` in the environment opens it on one server, for a test against a service of your own.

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
it and nothing is sent. The fatigue model learns from clicks per impression on
the spend ledger and its prior has no typical slope by ad age, so the figure
has nowhere to go until the model takes an age-dependent prior mean.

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
its median churn of each band. It is not blended into the account's churn
curve: in a simulation of 1000 contributing accounts the blend made young
accounts' forecasts much less biased but missed the 80% range more often on
small books, so it stays shown and not blended
(`PaybackBenchmarkPrior::BLEND_BY_DEFAULT`). Blended, it weighs as at most
three months of the account's own new subscribers, fading out between 6 and
12 months of history, and only while the account's own backtests are too
few to choose a curve.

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

## For developers

- A tool plugs in with a `Prosper202\Benchmarks\Definition` registered in
  `Registry::definitions()`, and a `ContributionSource` that answers its
  window figures. `Registry::forDatabase()` wires the real sources (the cron,
  the page's preview and deletes all build the registry with it); a tool
  without one answers nothing (`NullContributionSource`) and nothing is sent.
  `payback.lifetime` is `Sources\PaybackLifetimeSource`
  (`Ltv\Payback\Learning\PaybackLifetimeFigures`).
- `BenchmarkPriorSource` reads the published benchmark for a tool's prior,
  cached a day.
- The service URL is `BENCHMARKS_API_URL` (`connect.php`, with an
  environment override): https, or http to a loopback address only, with no
  redirects.
- `tests/fixtures/benchmarks-service/router.php` is a local stand-in built
  from the wire contract:
  `BENCHMARKS_STANDIN_DB=/tmp/standin.sqlite php -S 127.0.0.1:8788 tests/fixtures/benchmarks-service/router.php`,
  then `BENCHMARKS_API_URL=http://127.0.0.1:8788/api/v3/benchmarks`.
  Its authentication answers with the codes above: `BENCHMARKS_STANDIN_UNBOUND_KEYS`,
  `BENCHMARKS_STANDIN_INVALID_KEYS` and `BENCHMARKS_STANDIN_BLOCKED_INSTALLS`
  (comma-separated) and `BENCHMARKS_STANDIN_AUTH_DOWN` choose what it refuses,
  and `BENCHMARKS_STANDIN_NO_CODES` drops the codes.

### Contribution acknowledgements and read caching

The receiver acknowledges a contribution with HTTP 200 and
`ok`, `status`, `tool`, `version`, `period`, and `sha256`. Its status is
`stored`, `already_stored`, or `replaced`. It does not return a contribution
`receipt_id`. `ContributionSender` accepts that response and records its
status with a null receipt and null answer; the remote SHA-256 is not stored
as a local receipt. The SHA-256 covers the receiver's canonical JSON of
`group` and `values`, not the complete request or the local payload bytes.

Deletion has a separate acknowledgement: a 32-character lowercase hex
`receipt_id`, integer counts in `deleted`, and the `published` sentence.
A single-tool deletion names only that tool in `deleted`. Repeating a
completed deletion returns zero counts and a fresh receipt. The local send
row stores the receipt in `receipt_id` and the counts and sentence in
`answer`.

`BenchmarkReader` validates successful benchmark and privacy responses
before caching them. It applies the same check when reading an existing
cache entry, so malformed responses cached by an older installation are
fetched again. Ordinary uncoded read 403 and 404 responses still remain
cached for one day; authentication failures and malformed successful
responses do not. The stand-in's `BENCHMARKS_STANDIN_RESPONSE_FILE` test
setting points to a JSON object mapping endpoint names to HTTP 200 response
bodies. Cache regressions change that file between requests to prove
immediate recovery after a malformed response.

### Regression against the actual backend

`tests/Benchmarks/RealBackendSharingIntegrationTest.php` starts the backend
in its own PHP process and sends requests through the install's actual
client, sender, reader, and deletion queue. The fixture loads the backend's
real routes, middleware aliases, authentication, controller, validator,
store, migration, and release builder. It uses a private temporary SQLite
database for the backend and a disposable MariaDB/MySQL database for the
install. It does not load legacy Laravel dependencies into the install's
PHP 8.3 process.

The test's three cases assert:

- Exact native contribution acknowledgements without receipts; the
  unchanged sender sends once; an identical direct replay is
  `already_stored`; a changed body without `replaces: true` gets 409 at
  `contribution.replaces`; replacement changes one stored row.
- An old install gets 403 before contributing, then 404 before publication.
  The real builder produces a previous-period release; the reader consumes
  and caches it. Scoped deletion removes contributions and read markers,
  preserves another install and published releases, and a repeated delete
  receives zero counts with a new receipt.
- Two suppressed responses after real committed writes leave the local
  contribution or deletion queued. The next queue attempt recovers through
  three identical HTTP bodies and two local attempts. Contributions use
  only the owner's key; reads and deletes can fall back to another accepted
  key belonging to the same install.

The original payback fixture is ecommerce/europe/search/`<50`, with churn
`0.12`, `0.08`, `null`, and revenue kept `0.6`. Its independently specified
SHA-256 is
`bfc9faee93d20f8e985fc84dc612e31b1ba4a7134f63946318b9cb82d9c34097`.
Changing the first churn value to `0.14` yields
`32090610961bed02fe222494021d0155456b02b79832ad12590e8e4c8d479c46`.
`StandInContractTest` checks the same values, numeric/key-order
canonicalization, and deletion acknowledgement shapes in the stand-in.

The publication fixture lowers its threshold to one and uses zero noise
to make the real builder deterministic. This verifies the wire and
persistence contracts, not production privacy thresholds or statistical
quality. The fixture dispatches the real router rather than a deployed
web server or full application kernel. It runs the throttle middleware
with a fresh in-memory cache per request, so cumulative rate limiting and
backend MySQL concurrency require the backend's separate suites.

#### Execution

Run from a full Prosper202 checkout containing this fix. Install Prosper202's
Composer dependencies from its lockfile. Backend PR #79 has no committed
`composer.lock`; install its dependencies with a compatible Composer version
and retain the resulting lockfile when recording a validation run. The
install needs PHP 8.3+, PHPUnit 10, `mysqli`, `curl`, `mbstring`,
`pdo_sqlite`, and permission to start child processes. The backend needs
its compatible legacy PHP runtime (PHP 7.0 for PR #79) with `pdo_sqlite`.
The backend reference for these assertions is PR #79 head
`ba5b9d48bd28ca740470b01d166b890287898da4`; the install fix is based on
`1.9.80` at `56b74325c69db6ecb8936184f3be4c9ea915d589`, after PR #626 merged.

For an existing backend clone, a separate checkout pins that reference:

```bash
git -C ../backend-api fetch origin pull/79/head
git -C ../backend-api worktree add --detach ../backend-api-benchmarks-regression ba5b9d48bd28ca740470b01d166b890287898da4
export P202_BENCHMARKS_BACKEND_ROOT="$(cd ../backend-api-benchmarks-regression && pwd)"
export P202_BENCHMARKS_BACKEND_PHP=/usr/bin/php7.0
export P202_INSTALL_PHP=/usr/bin/php8.3
```

Install each checkout's dependencies with its corresponding PHP and compatible
Composer version (Composer 2.2 LTS supports the backend's PHP 7.0 runtime).
Use `--no-scripts` for the backend
fixture: it reads `vendor/autoload.php` directly and does not need an
application `.env`, compiled services, or a deployed database. The new
worktree does not inherit `vendor/` from the original checkout.

The database must be disposable: both sharing integration suites replace
the benchmark tables, and the real-backend suite also replaces fixture
users 9891 and 9892. The new suite requires `scratch` in the database name.
For a local test server allowing root without a password, create and select
the database as follows; substitute the credentials for your test server:

```bash
export P202_TEST_DB_HOST=127.0.0.1
export P202_TEST_DB_PORT=3306
export P202_TEST_DB_USER=root
export P202_TEST_DB_PASS=''
export P202_TEST_DB_NAME=p202_benchmarks_scratch
mysql --host="$P202_TEST_DB_HOST" --port="$P202_TEST_DB_PORT" --user="$P202_TEST_DB_USER" --execute='CREATE DATABASE p202_benchmarks_scratch CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
```

Run these commands separately and require nonzero executed test counts:

```bash
"$P202_INSTALL_PHP" -d memory_limit=1G vendor/bin/phpunit --no-configuration --bootstrap tests/bootstrap.php --fail-on-skipped --fail-on-empty-test-suite tests/Benchmarks/StandInContractTest.php
"$P202_INSTALL_PHP" -d memory_limit=1G vendor/bin/phpunit --no-configuration --bootstrap tests/bootstrap.php --fail-on-skipped --fail-on-empty-test-suite tests/Benchmarks/SharingIntegrationTest.php
"$P202_INSTALL_PHP" -d memory_limit=1G vendor/bin/phpunit --no-configuration --bootstrap tests/bootstrap.php --fail-on-skipped --fail-on-empty-test-suite tests/Benchmarks/RealBackendSharingIntegrationTest.php
```

The real-backend suite has three test methods and skips unless its database
and backend environment settings are present. `--fail-on-skipped` and
`--fail-on-empty-test-suite` make missing prerequisites or an empty test
selection fail the invocation. Run it by its explicit filename
without `--group integration`; that group selector would select no tests
in this class. The existing sharing suite contains the malformed-response
cache regressions and its other sender/deletion checks. Each real-backend
test creates and removes its own temporary backend database and process.
