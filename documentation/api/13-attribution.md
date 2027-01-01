# Attribution API

Multi-touch attribution: for every conversion, how much credit each click in
the visitor's journey gets, under each of the account's models. The
attribution worker computes the credits from the conversion ledger's outbox
(`202-cronjobs/attribution-worker.php`, also run by the minutely cron); these
endpoints manage the models and read what it computed.

Reads need the `view_attribution_reports` role permission and writes
`manage_attribution_models` (the same permissions the session pages check),
on top of the key's `attribution:read` / `attribution:write` scope. A
delete's `?dry_run=1` preview asks for what the delete asks for
(`manage_attribution_models`), and `?staged=1` runs the same role checks
before it records anything: a key without `view_attribution_reports` is
refused `403` there too, so the preview a staged change embeds is never a
way around a read the role does not allow.

## Endpoints

| Method | Path | Description |
| ------ | ---- | ----------- |
| `GET` | `/attribution/models` | The account's models (`?type=` filters) |
| `GET` | `/attribution/models/{id}` | One model |
| `POST` | `/attribution/models` | Create a model (honors `Idempotency-Key`; supports `?staged=1`) |
| `PUT` | `/attribution/models/{id}` | Partial update |
| `DELETE` | `/attribution/models/{id}` | Delete a model and its credits (`?dry_run=1` previews); never the default |
| `GET` | `/attribution/reports/breakdown` | Attributed conversions, revenue, cost, ROI and assists by a click dimension |
| `GET` | `/attribution/reports/journeys` | Journey length, time to convert, one-touch share by browser |
| `GET` | `/attribution/journeys` | Conversions in the range, newest first; with `ppc_network_id` or `ppc_account_id`, those that traffic source touched |
| `GET` | `/attribution/conversions/{id}/journey` | One conversion's touches, the signals that linked them, every model's credit |
| `GET` | `/attribution/queue` | The worker's backlog: waiting, failing (with the error), and why each row was queued; identity merges awaiting their re-queue, failing (`merges_failing`), each listed in `merge_rows` with its `last_error`; model changes awaiting their recompute (`models_awaiting_recompute`), failing (`models_failing`), each listed in `model_rows` with its `last_error` |
| `POST` | `/attribution/queue/retry` | Try the account's failed work again now: its failed conversions, merges and model changes are made due and the worker is run once. Answers `made_due` (`conversions`, `merges`, `models`), `worker` (`ran`; `busy` when another run held the lock and takes them next; `failed` when the run itself failed, logged, and the cron job's next run takes them; `idle` when nothing was waiting on a failure, so nothing was run; `waiting` when the account asked less than 30 seconds ago, with `retry_after_seconds`) and `queue`, the backlog after. No body |
| `GET` | `/attribution/exports` | Export jobs, newest first (`?status=`, `?limit=`) |
| `GET` | `/attribution/exports/{id}` | One export job |
| `POST` | `/attribution/exports` | Queue an export: a breakdown written to CSV, now or at `run_at`, optionally to a webhook (honors `Idempotency-Key`; supports `?staged=1`) |
| `GET` | `/attribution/exports/{id}/download` | The export's CSV (`text/csv`) |
| `POST` | `/attribution/exports/{id}/retry` | Run a failed export again, or send the file its webhook did not take again |
| `DELETE` | `/attribution/exports/{id}` | Delete an export and its file (`?dry_run=1` previews); not while it runs |

## Models

| Type | Credit | `weighting_config` |
| ---- | ------ | ------------------ |
| `last_touch` | The converting click gets 1 | `{}` |
| `first_touch` | The oldest click in the window gets 1 | `{}` |
| `linear` | Every click gets 1/n | `{}` |
| `time_decay` | `2^(-age / half_life)`, normalised | `{"half_life_hours": 48}` (0 < h ≤ 8760) |
| `position_based` | First and last get their weights, the middle shares the rest; with two clicks the ends renormalise | `{"first_weight": 0.4, "last_weight": 0.4}` (each 0–1, together ≤ 1) |

Fields:

| Field | Type | Notes |
| ----- | ---- | ----- |
| `model_name` | string | Required on create; unique per account (by slug) |
| `model_type` | string | Required on create; one of the five above, nothing else |
| `weighting_config` | object | A JSON object, never a string. Unknown keys and non-numbers are refused (422 names the key) |
| `lookback_days` | integer | 1–365, default 30. Clicks older than this before the conversion earn nothing under this model; the converting click always does |
| `status` | string | `active` or `inactive`. `invalid` is set by the engine when a stored definition no longer validates, with `status_reason` |
| `is_default` | boolean | Every account has exactly one default. Setting it on one model moves it; unsetting it is refused, as are deleting or deactivating the default |
| `recompute_pending` | boolean | Read-only: the worker has not yet recomputed this model's credits after its last change |

Every account gets a `last_touch` default when it is created (and on upgrade).

**Conversions from before the upgrade.** An upgraded install's conversions
are brought into attribution after the upgrade, not during it: the upgrade
marks the clicks it found, and the worker (every minute, from
`202-cronjobs/index.php`) walks them in bounded chunks, queuing each lead
click at the value it held with reason `backfill`. A backfilled conversion
reports on its click's day. While the walk runs, `GET /attribution/queue`
(`data.backfill`) and the breakdown and journey reports (`meta.backfill`)
carry `{in_progress, started_at, clicks_examined, baselines_queued, percent,
note}` — reports over dates before the upgrade are incomplete until it
finishes — and the Attribution page says so; the field is `null` once it has
finished, and always on a fresh install.
Changing a model's type without sending `weighting_config` resets the config
to the new type's defaults.

A change to what a model computes (type, config, lookback, activation) is
recomputed by the worker for every attributed conversion of the account,
from the stored journeys; a lookback wider than a journey was built with
rebuilds that journey from the identity graph first. Deactivating a model
deletes its credits in the same write.

## What a journey is

The clicks carrying the converting click's canonical visitor key (the
identity graph: tracking-domain cookie, landing-page id, signed customer id —
never IP or user agent), within the journey lookback before the conversion,
across all campaigns, up to and including the converting click. Bot clicks
(`click_bot = 1`, see [Bot clicks](09-clicks.md#bot-clicks)) are excluded,
except the converting click itself; repeat-IP ("filtered") clicks are kept,
since a person's second click of the day is one. At most 25 touches, newest
kept (`truncated` says so). A converting click with no visitor key is a one-touch journey
(`identified: false`).

A click a redirector link re-clicked has a row for each visit
([Clicks](09-clicks.md#a-click-a-redirector-link-re-clicked)) and is one
touch, at the time its visitor row holds (when the graph first linked it). The
journey names it by its latest visit: that visit's campaign, and the traffic
source the click keeps from its first visit (`touches[].campaign_id`,
`ppc_account_id`). It is left out as a bot when its latest visit is one. The
converting click is the last touch only, even when the conversion credits a
visit later than its visitor row. A journey built before 1.9.79 could list
such a click once per visit, and keeps those touches until it is rebuilt.

A conversion counts when its ledger row is payable, not deleted, not
superseded, and not reversed to nothing; its value is its amount net of the
reversals that name it. A row that stops counting loses its credits; one
that starts counting again gets them back.

## Breakdown

```
GET /attribution/reports/breakdown?group_by=campaign&model_id=3&compare_model_id=4&period=last7
```

| Parameter | Default | |
| --------- | ------- | - |
| `group_by` | `campaign` | `campaign`, `traffic_source`, `landing_page`, `keyword`, `c1`–`c4`, `country`, `device`, `day` |
| `model_id` | effective | Without it each conversion is read under its campaign's `attribution_model_id` when that model is active, otherwise the account default |
| `compare_model_id` | | A second model; adds `compare_*` columns |
| `period` | last 30 days | `today`, `yesterday`, `last7`, `last14`, `last30`, `last90`, `thismonth`, `lastmonth`, `thisyear`, `lastyear`, `alltime` — the reports' periods ([Reports › Periods](11-reports.md#periods)): calendar ones start at the account's midnight; `alltime` is from the first click |
| `time_from`, `time_to` | | Unix seconds, a date (`2026-10-01`, in the account's timezone; `time_to` runs through its last second) or a time with its offset; `time_from=0` is all time; exclusive with `period` |
| `limit` | 100 | 1–1000 |
| `offset` | 0 | Rows to skip. Rows keep the report's order (attributed revenue in the account's currency, highest first, then `key`) and `meta.groups` is how many there are, so a larger `offset` reads the rows past the first `limit` |
| `keys` | | Only these rows: 1–1000 row keys as `data[].key` returns them, comma-separated. Rows keep the report's order, `meta.groups` counts the matches and `totals` still cover the whole report. Every request computes the whole report, so asking for a few rows by key is one computation where paging is one per page |
| `cohort` | `conversion` | `conversion`: the conversions made in the range, credited to clicks of any age. `click`: the credit and assists that land on clicks made in the range, whenever they converted (see below) |
| `ppc_network_id`, `ppc_account_id` | | Only clicks from this traffic source, or this traffic source account (422 for one the account does not have). A `c1` value used on two sources is then that source's alone. See below |

Unknown parameters are refused (422), as is a model that is not the
account's; an inactive or invalid model answers 409 with the reason.

Each row: `key`, `name`, `clicks` and `cost` (the dimension's own clicks in
range), `attributed_conversions` (Σ credit), `attributed_revenue`, `roi`,
`assisted_conversions` (conversions in range whose journey has a touch in the
dimension before the converting click). Money is an exact decimal string. The
credited range is the conversions' `conv_time`; the cost range is the clicks'
`click_time`. `cost` is the reports': a click's share of what the platform
billed where the [spend ledger](11-reports.md#cost-from-the-spend-ledger) has
its ad and hour, its CPC otherwise. The answer then carries `spend_ledger`, as
a report does, and `cost` is read from the clicks rather than the report
rollup. Bot clicks are left out of `clicks` and `cost`.
`totals.attributed_revenue` is the counted value of the conversions in range,
the same under every model.

`attributed_revenue`, `cost` and `roi` are in the row's `currency`, the
account's. What a row was credited in another currency is not added to it: it
is listed in `other_currencies` (`currency`, `attributed_conversions`,
`attributed_revenue`; `compare_other_currencies` under the comparison model),
which a row in one currency does not have, and the totals list theirs the
same way. `attributed_conversions` counts every conversion, and `roi` is
`null` where another currency's amount is part of what the row earned, since
nothing converts it. Rows are ordered by the revenue in the account's
currency.

A re-clicked click is
read at its latest visit: its click and cost count once, at that visit's
time and in its dimension (the cost is its first visit's, which it keeps),
and the credit and assists that land on it fall in that dimension too; before
1.9.79 they counted once per visit
([Reports](11-reports.md#a-click-a-redirector-link-re-clicked)).

Under `group_by=day` a row's `key` (and `name`) is a date, `YYYY-MM-DD`, in
the account's time zone, which `meta.timezone` names (the user's
`user_timezone`, UTC when unset): a conversion at 03:30 UTC on 8 March is on
7 March for an account in New York, and one at 18:45 UTC on 1 October is on
2 October for an account in India. An export grouped by day uses the same
zone. (The days used to be the database connection's, which was the
server's zone for the API and UTC for an export.)

With `cohort=click` the credited range is the `click_time` of the click each
credit lands on (a re-clicked click's latest visit), and an assist is an
assisting touch whose click's latest visit is in the range, for a conversion
at any time. A row is then what its own clicks in the range earned
against what they cost, which is how the classic reports count: last-touch
credit in the click cohort is the classic row's revenue. Under `group_by=day`
credit falls on the click's day. `totals` covers the credit on clicks in range
(`conversions` counts each conversion with any such credit once), so it
differs by model. A click cohort report is always computed in full, since the
report rollup is kept by conversion hour. `meta.cohort` says which cohort was
read.

With `ppc_network_id` or `ppc_account_id`, every column is that source's
clicks' alone: their credit, assists, clicks and cost. Credit is still split
over each conversion's whole journey, so a row holds the source's share of it
and `totals` is what the source earned under the model. The report is computed
in full. `meta.ppc_network_id` and `meta.ppc_account_id` say what it was
narrowed to.

## Sales a traffic source touched

```
GET /attribution/journeys?ppc_account_id=7&limit=5
```

The conversions made in the range (`period`, or `time_from`/`time_to`; the last
30 days without either), newest first, that had a click from the source
anywhere in the journey, whether or not that click was the last one. `limit` is
1–500 (default 50); `offset` and `truncated` read on. Without a source, every
conversion in the range.

Each row: `conv_id`, `conv_time`, `touches` (the journey's clicks),
`source_touches` (how many were the source's), `source_converted` (whether the
converting click was), `amount`, `recorded_amount`, `counted`, `currency` (what
both amounts are in, `null` when none was recorded), `campaign_id`,
`campaign_name`, `identified` and `truncated`. A conversion the worker has not
built a journey for yet (`/attribution/queue`) is not listed.

## Exports

An export is a job the export runner (`202-cronjobs/attribution-exports.php`,
also run by the minutely cron) picks up once its `run_at` has come: it builds
the breakdown the job names — every group, no row limit; more than 50,000
groups fails the job with the reason rather than cutting it — writes it as
CSV, and, when the job has a `webhook_url`, POSTs the file there. Creating,
reading, retrying and deleting exports needs `view_attribution_reports`.

| Field | Default | |
| ----- | ------- | - |
| `group_by` | `campaign` | A breakdown dimension |
| `model_id` | the account default | Stored as the id, so the job reads a fixed model |
| `compare_model_id` | none | Adds `compare_*` columns |
| `period` or `time_from`/`time_to` | the last 30 days | As in the breakdown; Unix seconds are JSON numbers, dates and times with an offset are strings |
| `run_at` | now | Unix seconds, at most a year ahead |
| `webhook_url` | none | See below |
| `webhook_secret` | generated | 16–255 printable characters; returned once, in the create response |

The CSV's columns are the breakdown row's: `key, name, clicks, cost,
attributed_conversions, attributed_revenue, roi, assisted_conversions` (and
`compare_attributed_conversions, compare_attributed_revenue, compare_roi`),
then `currency`. A row that earned in another currency is followed by a line
for it, with its `key` and `name`, that currency (`not recorded` when the
conversions recorded none) and the revenue in it; its other cells are empty.
`cost` is what the breakdown answers when the export is built, billed spend
included. Money and credit are exact decimals. A text cell starting with `=`, `+`, `-`
or `@` gets a leading apostrophe, because keywords and c1–c4 come from click
URLs anyone can write.

**Webhooks.** The URL must be `https://host[:port][/path]`, spelled plainly
(no user name, fragment or backslash). The host is resolved and every
address it resolves to must be public: private, loopback, link-local (where
cloud metadata answers), carrier-grade NAT, documentation, benchmarking,
multicast and reserved ranges are refused, IPv6 unique-local and link-local
too, and an IPv4 address carried inside IPv6 (`::ffff:10.0.0.1`,
`64:ff9b::a9fe:a9fe`) is judged as the IPv4 address. Other spellings of an
address (`2130706433`, `0x7f.1`, `0177.0.0.1`) are refused by name. The check
runs when the export is saved (a 422 on `webhook_url`) and again when it is
sent; the connection goes to the address that passed, with the host pinned,
TLS verified against the host name, no proxy and no redirects. An operator
whose receiver is on their own network can allow that network with
`define('P202_WEBHOOK_ALLOW_NETWORKS', '10.20.0.0/16');` in `202-config.php`;
link-local and the metadata endpoints can never be allowed, and an entry that
does not parse stops every webhook until it is fixed. A server that reaches
the internet only through a proxy names it on Account › Settings › Egress
proxy (an admin's page: the proxy URL, a user name and password under
Advanced that are never shown again, and a Test connection button), or with
`define('P202_EGRESS_PROXY', 'http://proxy.example:3128');` in
`202-config.php`, which overrides the saved one (an `https://` proxy, and
`user:password@` before the host, percent-encoded, are read too; the port is
required). Each webhook is then
checked here as before, its host looked up by this server, and sent through a
CONNECT tunnel to the address that passed: the proxy is never asked to look
up the name, and must allow CONNECT to the receiver's port. An address only
`P202_WEBHOOK_ALLOW_NETWORKS` admits is reached directly, as without a proxy.
A value that does not read as a proxy URL, or a saved one that cannot be
read, stops every webhook, postback, Slack notice, sync and destination, and
every call to my.prosper202.com and the other fixed services, until it is
fixed; nothing is sent around the proxy instead. The same setting, and
the same address rules, govern the LTV webhooks ([20-ltv.md](20-ltv.md#webhooks))
and, with http:// allowed, the traffic sources' server-to-server postbacks
([27-setup.md](27-setup.md#an-accounts-pixels--ppc-accountsidpixels)).

Each delivery is signed the [Standard Webhooks](https://www.standardwebhooks.com/)
way, as an LTV webhook's is ([Verifying a delivery](20-ltv.md#verifying-a-delivery)):
`webhook-id` (the same on every try to send one export), `webhook-timestamp`
and `webhook-signature`, which a Standard Webhooks library verifies with the
export's secret. The secret generated for an export is a `whsec_` one; one you
choose is used as its own bytes (a library takes it as `whsec_` followed by its
base64), and one starting `whsec_` must be base64 after the prefix. It also
carries `X-P202-Export-Id` and `X-P202-Delivery-Attempt`, and, through 1.9.82,
`X-P202-Timestamp` and `X-P202-Signature: sha256=<hex>`, the HMAC-SHA256 of
`<timestamp>.<body>` under the export's secret, which 1.9.83 stops sending.

An export is `completed` once its file is written, whatever the webhook does;
`webhook_delivery` says how sending the file went (null without a webhook). No
connection, a timeout, 5xx, 408 or 429, a host that does not resolve, or a
`P202_WEBHOOK_ALLOW_NETWORKS` that does not parse is tried again up to 21 times
over about three days, by the rules of every
[outbound delivery](../features/outbound-deliveries.md); a redirect, another
4xx or a refused address fails the delivery at once. Each try sends the same
file: the export does not run again. `reason` has the status the receiver
answered, never its text or where it redirects to. A failed delivery is sent again by
`POST /attribution/exports/{id}/retry` or `POST /deliveries/export/{id}/replay`,
unless its file is gone.

```bash
curl -H "Authorization: Bearer $KEY" -X POST "$URL/api/v3/attribution/exports" \
  -d '{"group_by":"traffic_source","model_id":2,"period":"last7","webhook_url":"https://hooks.example.com/p202"}'
curl -H "Authorization: Bearer $KEY" -o export.csv "$URL/api/v3/attribution/exports/7/download"
```

## Examples

```bash
curl -H "Authorization: Bearer $KEY" -X POST "$URL/api/v3/attribution/models" \
  -d '{"model_name":"Decay 24h","model_type":"time_decay","weighting_config":{"half_life_hours":24}}'

curl -H "Authorization: Bearer $KEY" "$URL/api/v3/attribution/reports/breakdown?group_by=traffic_source&model_id=2"

curl -H "Authorization: Bearer $KEY" "$URL/api/v3/attribution/reports/breakdown?group_by=c1&ppc_network_id=3"

curl -H "Authorization: Bearer $KEY" "$URL/api/v3/attribution/journeys?ppc_account_id=7&limit=5"

curl -H "Authorization: Bearer $KEY" "$URL/api/v3/attribution/conversions/1234/journey"
```

The CLI equivalents are `p202 attribution model …`, `p202 attribution
breakdown`, `p202 attribution journeys`, `p202 attribution journeys list
--touched-by ppc_account:<id>`, `p202 attribution journey <id>`,
`p202 attribution queue` and `p202 attribution export …`. The dashboard,
Account › Attribution, reads and writes through the same controller.
