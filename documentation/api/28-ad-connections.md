# Ad connections API: ChatGPT Ads through its Advertiser API

An ad connection is a ChatGPT Ads (OpenAI Ads) ad account reached with its
**Advertiser API key**, pasted once. Prosper202 checks the key with OpenAI,
reads the account's name, currency and time zone, and can then set up the
pixel, the Conversions API key, the ChatGPT Ads destination and the event
settings in that account for you. Setup › Destinations › ChatGPT Ads does the
same in the web UI, and `p202 ad-connection` from the command line.

| Method | Path | |
| ------ | ---- | - |
| `GET` | `/ad-connections` | List: the account each reaches, `status`, `credentials_set`, what setup made |
| `POST` | `/ad-connections` | Connect: `api_key` (and `ppc_account_id`, the traffic source account it is for) |
| `GET` | `/ad-connections/{id}` | One |
| `PATCH` | `/ad-connections/{id}` | `api_key` (must reach the same ad account), `ppc_account_id` (`null` unlinks) |
| `DELETE` | `/ad-connections/{id}` | Delete: its keys are erased here; nothing is removed at OpenAI (`?dry_run=1` previews) |
| `POST` | `/ad-connections/{id}/check` | Read the account again |
| `POST` | `/ad-connections/{id}/setup` | Find or make the pixel, Conversions API key, destination and event settings |

Every route asks for the role permission `access_to_setup_section` and the
scope area `ad-connections` (`ad-connections:read`, `ad-connections:write`).
A check writes what OpenAI said onto the connection (its status and
`last_error`), so it needs `ad-connections:write`. Connecting, `PATCH`, `DELETE` and
`/setup` handle the key itself, so they also need a key with full access or
global `write`: an area scope is not enough, and an AI connection's key
(which holds area scopes only) can read connections and change campaigns but
never touch the key.
None can be staged: a body carries a key, and a check or setup is a call to
OpenAI. `dry_run` previews only the delete; anywhere else it is a `422`.

## Keys are write-only

`api_key` and `conversions_api_key` are taken and never served: answers say
only `credentials_set`, the keys are stored encrypted (AES-256-GCM, bound to
the connection and its owner) and taken out of every message, and the CLI
reads them from a file or piped stdin and never prints them.

## Connecting

```
POST /api/v3/ad-connections
{"api_key": "<Advertiser API key>", "ppc_account_id": 4}
```

The key is checked with OpenAI's `GET /ad_account` first. A key OpenAI
refuses (401, 403) is answered `422` naming `api_key`, and nothing is stored.
One connection per ad account. `currency_matches_account` is false when the ad account bills in
another currency than this account's: conversions are sent as they are,
and spend is not converted.

`status` is `connected`, `key_refused` (the last check was refused: replace
the key) or `credentials_unreadable`. A check that got no answer keeps the
status and says why in `last_error` (see below for its HTTP answer).

The keys are sealed with one credential key per install, the row of
`202_deployment_secrets` whose `secret_name` is `ad_connection_credential`.
When that row is there and is not 64 lower-case hex characters, nothing can
be sealed or opened: connecting, replacing a key, a check and a setup answer
`422` naming `api_key` with the mend, which is for someone with database
access to delete that one row and then replace each connection's Advertiser
API key (a new credential key is made with the first one).

## When OpenAI cannot be asked

An outage or a rate limit at OpenAI says nothing about the key, so it is
never a `422`. Connecting, replacing a key (`PATCH` with `api_key`), a check,
a setup and a real test event (`POST /destinations/{id}/test` with `real`)
answer:

| Status | When | Body |
|--------|------|------|
| `503` with `Retry-After` | No answer from OpenAI, or a 5xx of its own | `details.reason` `unreachable` |
| `429` with `Retry-After` | OpenAI answered 429, or this install is holding to OpenAI's per-minute limits | `details.reason` `rate_limited` |
| `502` | OpenAI answered something its API does not document (an ad account with no id, currency or time zone; a list with no `data`; a create naming nothing it made), or refused the request itself with a 4xx that is not about the key | `details.reason` `unreadable_answer` |

`details.upstream` is `openai_ads`. Nothing is stored by a connect or a key
replacement that ends this way, and no test event was sent. A **check** still
records the try (`last_error`, `checked_at`) and leaves `status` as it was
(so a connection already `key_refused` stays so beside an outage's
`last_error`, until a check that is answered); the connection is in
`details.connection`. A check OpenAI *refuses* was made, and is a `200` with
`status` `key_refused`.

A **setup** answers by this rule. A step *did something* when it came out
`created`, `found`, `given` or `changed`, or when event settings were made or found
though the step failed. `kept` (what an earlier run made) is not this run
doing something.

| A setup in which | Answer |
|------------------|--------|
| a step did something | `200`, each step's outcome, failed ones included |
| no step did something, and OpenAI refused the stored key (401, 403) | `422` naming `api_key`; the connection's `status` becomes `key_refused` |
| no step did something, OpenAI was not reached or was limiting requests | `503`, or `429` when every such answer was the rate limit; the steps in `details.steps` |
| no step did something, and OpenAI's answers could not be used | `502`; the steps in `details.steps` |
| no call to OpenAI failed (every step kept, skipped or needs input) | `200` |

A refused key also marks the connection `key_refused` in a run that did
something. A real test event that OpenAI refuses (a 400 about the event, a
refused Conversions API key) is OpenAI's verdict, a `200` with `sent` false.
`p202 ad-connection` and `p202 destination test --real` exit 4 (server) or 7
(rate limited) for the 5xx and 429 answers, with a hint to wait and run the
command again, and 1 with the key hint for a refused key. After a `503` to
`--real` the event may still have reached OpenAI, so that hint says to look in
Ads Manager before sending another.

### A real test event, and checking it again

A real test event is sent once and then OpenAI's recent events
(`GET /conversions/events?pid=&limit=50`) are read. That list is a sample of
at most 50 recent events, with no paging and no event id, so the event is
known by its channel (`server_to_server`), its type and the second it was
stamped with; not finding it never means it was lost. The answer's `state`:

| `state` | Meaning |
|---------|---------|
| `arrived` | The list shows it. |
| `not_listed` | OpenAI took it; the list was read and does not show it yet. Not a failure. |
| `unread` | OpenAI took it; the list could not be read, so nothing is known of it. |
| `stream_off` | OpenAI answered 404 to the list: the ad account's event stream is off. Look in Ads Manager › Conversions. |
| `not_sent` | OpenAI refused the event (`sent` false). |

Each real event is one more conversion OpenAI counts, so after `not_listed`
or `unread` read again with `{"check_sent_at": <sent_at>}`
(`p202 destination test <id> --check-sent-at <sent_at>`, *Check again* on the
page), which only reads and sends nothing. Every test is logged as a delivery
of kind `test`, a real one with `real: true` in its `summary`, and a check is
made only for a time that log shows a real test event was sent at; any other
time is a `422` naming `check_sent_at`. More than 15 minutes after the send it
answers `too_late`, as OpenAI's list reaches no further back. A check whose
reads of the list all fail is answered by the table above (`503`, `429`,
`502`), or a `422` naming `connection` when OpenAI refuses the Advertiser API
key: never `not_listed`.

## Setup

```
POST /api/v3/ad-connections/1/setup
{"event_types": ["order_created", "lead_created"]}
```

Four steps run in order, each answered in `steps` with an `outcome` and a
`detail`:

| Step | Does | Outcomes |
| ---- | ---- | -------- |
| `pixel` | Finds the account's web pixel, or makes one named Prosper202; with several, asks which (`pixel_source_id`) | `created`, `found`, `given`, `kept`, `needs_input`, `failed` |
| `conversions_key` | Makes a Conversions API key and stores it encrypted | `created`, `given`, `kept`, `needs_input`, `failed` |
| `destination` | Makes the `openai_ads` destination with the pixel and key (scope `oppref`, the first event type), or moves the one it made to a pixel given since | `created`, `changed`, `kept`, `needs_input`, `unavailable`, `failed` |
| `event_settings` | Finds or makes one event setting per event type on the pixel's source, 30-day click window | `created`, `found`, `needs_input`, `failed` |

`skip` leaves steps out (`["destination"]`). What a step made is kept, so
setup run again makes nothing it already recorded: the pixel and event
settings are looked for in the ad account first, and the destination is made
and recorded under one lock. An enabled `openai_ads` destination of the
account that already sends to the pixel (one made by hand, or by a connection
since deleted) is used instead of a second one: the step is `kept`, and its
Conversions API key is replaced with this connection's. One that is switched
off is left as it is and the step is `needs_input`: switch it on or delete
it, then run setup again.

A run given another pixel (`pixel_id`, or `pixel_source_id`) moves the
destination setup made before to it: the pixel and the Conversions API key
(the one given in the run, else this connection's) change in one write, the
rest of the destination stays as it is, and the step is `changed`.
Conversions still waiting to be sent go to the new pixel, and `detail` says
how many; those sent before are not sent again. When another enabled
destination already sends to that pixel, that one is used and the first is
left sending where it did, which `detail` says. A run given no pixel never
moves a destination: one you pointed at another pixel yourself stays there,
and `detail` names both pixels. A new `conversions_api_key` or pixel reaches a
destination limited to a campaign deleted since. If the destination cannot be
changed, the step is `failed`, it keeps the pixel and key it had, and `detail`
says what to mend.

Every create carries an `Idempotency-Key` built
from this install, the connection, the ad account and what is made, but
OpenAI documents that header for campaigns, ad groups and ads, not for
pixels, Conversions API keys or event settings, so do not rely on it there.
If the answer to making a Conversions API key is lost (a timeout), the next
run makes another, and the first stays in Ads Manager unused: delete it there.

Pixel management and Conversions API key creation are switched on per ad
account by OpenAI. Where they are off, OpenAI answers `404 Not found`, and
the step is `needs_input` and says so: make the pixel or key in Ads Manager
and give `pixel_id` with `source_id` (the pixel's `clidsrc_…` id), or
`conversions_api_key`.

Requests to OpenAI are held under its limits (600 a minute per endpoint,
1,200 in all, per ad account) and a 429 is never retried by itself.

## Campaigns, ad groups and ads

Read from OpenAI and changed there, live, through the connection's key.
Setup › Destinations › ChatGPT Ads › *campaigns* shows the same, with the
pause and activate buttons behind a confirm.

| Method | Path | |
| ------ | ---- | - |
| `GET` | `/ad-connections/{id}/campaigns` | A page: `status`, `serving_issues`, `budget` (micros), `query_string_template`, `conversion_event_setting_ids`; `limit` (1-500), `after` (the answer's `meta.after`) |
| `GET` | `/ad-connections/{id}/ad-groups` | The same for ad groups, with `context_hints` and `bidding_config`; `campaign_id` narrows |
| `GET` | `/ad-connections/{id}/ads` | The same for ads, with `review_status` and `review_reason`; `ad_group_id` narrows |
| `GET` | `/ad-connections/{id}/{campaigns,ad-groups,ads}/{objectId}` | One, by OpenAI's id (`cmpn_…`, `adgrp_…`, `ad_…`) |
| `POST` | `/ad-connections/{id}/{campaigns,ad-groups,ads}/{objectId}/pause` | Pause it at OpenAI |
| `POST` | `/ad-connections/{id}/{campaigns,ad-groups,ads}/{objectId}/activate` | Activate it |
| `POST` | `/ad-connections/{id}/{campaigns,ad-groups,ads}/{objectId}/template` | Set `landing_page_configuration.query_string_template`: `template`, or without it the generic ChatGPT Ads template (not a tracker's own: Get Links adds a landing-page tracker's `t202id`, the source's own placeholders and the link's other variables). A `template` that sets `oppref` is a 422 naming `template`, with nothing sent: OpenAI adds its click id to the URL itself and refuses a template that sets it |
| `POST` | `/ad-connections/{id}/campaigns/{objectId}/event-settings` | Add `event_setting_ids` (or the ones setup made) to the campaign's own |
| `POST` | `/ad-connections/{id}/ad-groups/{objectId}/hints` | Replace the ad group's `context_hints` with `hints` (1 to 2,000, each 1 to 500 characters, no duplicates). Direct and staged writes need `expected`, the list returned by a dry run. If the list has changed at OpenAI, the write returns `409` with `details.reason` `stale` and sends nothing. `change.context_hints` gives `added`, `removed` and `kept`. `previous` gives the list replaced. |
| `POST` | `/ad-connections/{id}/ad-groups/{objectId}/target` | Set Target CPA: `target` (an amount such as `"42.50"`, converted to micros exactly), keeping the billing event and `custom_audience_bid_multipliers`. An ad group on another strategy is a `422` naming `switch_strategy` unless `switch_strategy` is true |
| `POST` | `/ad-connections/{id}/campaigns/{objectId}/ad-groups` | Create an ad group: `name`, `hints`, `theme` (1 to 40 of a-z, 0-9, `-`, `_`), `like_ad_group` (an ad group of this campaign whose bidding, multipliers and template are copied; `422` naming it otherwise); optional `target`, `template`, `status` (`paused` by default). `p202_theme=<theme>` is set in the template. The answer includes the created `id` and whether its saved settings were verified |
| `GET` | `/ad-connections/{id}/spend` | Spend, impressions and clicks by campaign: `since`, `until` (whole days in the ad account's time zone, at most 365); yesterday there without them |

Every write reads the object first, can be proposed with `?staged=1` (a
person applies it, as any other proposal; the proposal's `preview` shows the
object and what would change) and previews with `?dry_run=1`: the answer
says what would change (`change`, from and to), and nothing is sent. A
write answers what it replaced in `previous`, and `unchanged: true` when
there was nothing to change and nothing was sent. An archived object is
neither paused nor activated, and a campaign whose end time has passed is
not activated (`422` naming `id`). OpenAI's `conversion_event_setting_ids`
replaces the list, so attaching reads the campaign, adds the ids and writes
the list back; when OpenAI's answer has no readable list nothing is sent
(`502`), since writing only the new ids would remove the campaign's own. An
id that is not shaped like OpenAI's is refused before it reaches a request.

When `like_ad_group` has an incomplete or unsupported bid, or a bid
setting Prosper202 does not know and would leave out of the copy, the create
returns `502` with `details.reason` `unreadable_answer` before sending
anything. Choose another source group or set an explicit `target`.
Both creates and Target CPA updates require a readable billing event
and readable audience bid multipliers if present.

An ad-group create stages only with a readable preview. Applying that
proposal uses the saved bid, status, hints and template, even if the group
they were copied from changes. Each attempt on the same proposal sends the
same request and idempotency key. A direct request reuses its key
for the same given inputs while OpenAI retains it. The direct request still
reads the source group before it sends the body.

If OpenAI may have created the group without returning its ID, a `502`
reports `details.reason` `unconfirmed`. For both direct and staged writes,
`details` includes `action` (`create-ad-group`), `connection_id` and
`campaign_id`. Use `GET /ad-connections/{connection_id}/ad-groups?campaign_id={campaign_id}`
to check for the new group before submitting another create. Follow
`meta.after` to check subsequent pages.

An ad-group create with a returned ID has `created: true`. If the returned
settings differ or are incomplete, the answer also has `verified: false`
and `unverified_fields`. Inspect the created group before activation.

For API keys held to AI agent limits, Target CPA updates use the bid
checks against the current comparable Target CPA. A strategy switch with
no comparable current bid calls for human approval. Creating an active ad
group uses the checks for turning on an ad group within its parent campaign.
Creating a paused group is a setup change. A `target` given to either is also
checked as a bid change from the group it copies. A new group counts as
changed when it is created, and a paused one is checked by its bid when it is
turned on. A proposal applied after the copied group's bid changed is checked
from the bid it has now ([AI agent limits](32-agent-guard.md)). Previews
remain read-only.

For other writes, OpenAI's answer or a read of the object after the write
must name the object asked for with the change on it.
When neither does, the answer is `502` with `details.reason`
`unconfirmed` (and the object as OpenAI shows it in `details.record` when
it could be read): it may have been applied, so read it (`GET` the object,
`p202 ad-campaign get`) before sending it again.

An object the ad account does not have is a `404`, with OpenAI's words, and
a key OpenAI refuses is a `422` naming `api_key` (replace it with `PATCH`).
OpenAI refusing the request itself (a 400 or 409, such as a campaign it
will not activate) is a `409` with its reason, `details.reason` `refused`:
sending it again unchanged gets the same answer. OpenAI not reached, its
rate limit and an answer that cannot be used are answered as under *When
OpenAI cannot be asked* above: `503` or `429` with `Retry-After`, or `502`,
never a `422`. A write that got no answer (a timeout, OpenAI's 5xx) may
have been applied: its `503` says so, and the object is read before it is
sent again. A read shows nothing rather than an empty account.

Spend is OpenAI's figure in major units of the ad account's currency (as
its Reporting reference gives spend, CPC and CPM; budgets are micros). A
row naming no campaign, naming one twice, or with a spend, impression or
click figure that is not a number (OpenAI's `null` means it has none yet,
not zero) refuses the whole answer (`502`), as does a next page whose cursor
does not move on; no total is made from what could not be read.

The same from the command line: `p202 ad-campaign list|get|pause|activate|set-template|attach-events|spend|set-hints|set-target|create-ad-group`
(the hint, target and ad group tools `ad_campaign_set_hints`, `ad_campaign_set_target` and
`ad_campaign_create_ad_group` load on request too),
and, for an AI assistant on this computer (`p202 mcp`), the tools
`ad_campaign_list`, `ad_campaign_pause`, `ad_campaign_activate` and
`ad_campaign_spend`, with `ad_connection_list`, `ad_connection_check` and
`destination_list`: they load on request through `get_more_tools`. The
four campaign tools and `ad_connection_list` (account name, currency, time
zone and status; never a key) are also offered to an AI app connected
through Tracking202's MCP server (its key reaches the `ad-connections`
area); the check and the destination tools are local only. A proposal-only
connection proposes a pause for you to apply.

A money-loss alert for spend without conversions names the ChatGPT Ads
campaigns its clicks came from (the `campaign_id` the tracking template puts
on each click, on a traffic source account linked to a connection) and how
to pause them; its webhook payload carries `chatgpt_campaigns`
(`connection:campaign` pairs, each campaign with the connection that
reaches it) and `chatgpt_campaign_ids`.
