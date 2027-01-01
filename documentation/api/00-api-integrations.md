# Prosper202 REST API v3

Prosper202 includes a full REST API (v3) for managing campaigns, tracking clicks, reporting, attribution, forecasting, user management, server-side sync, and system administration. The API returns JSON and follows standard REST conventions.

## API Endpoint

The base URL depends on your tracking domain:

```
https://[[your-Prosper202-domain]]/api/v3/
```

## Authentication

All endpoints (except `/system/health` and `/versions`) require a Bearer token:

```
Authorization: Bearer <api_key>
```

API keys are managed through **My Account > Personal Settings** in the Prosper202 UI, or programmatically via the `/users/{id}/api-keys` endpoints (see [Users](14-users.md)).

Create a separate API key for each integration so you can revoke access individually.

A key works only while its user does: the keys of a user removed in
**My Account › User Management** are `401 Invalid API key.`, and the keys of a user
switched off there (not Active) are `401` with `The account this API key
belongs to is deactivated…` until the user is switched on again — on the
legacy v1 and v2 APIs too, as the sign-in page refuses them. A deactivated
user's keys used to keep working with the user's role.

### Signed in by the session (a page on the same origin)

A page served from the same origin as Prosper202, such as a dashboard, may
call the API with the session cookie the sign-in set and no key. The
session is read as the pages read it: on every call the user's standing and
session generation are read again, so switching the user off or changing
their password (in any browser) ends the access on the next call, `401`.
The role's permissions apply as for a key; a session holds every scope.

Every method but `GET` and `HEAD` sends the session's anti-CSRF token in an
`X-P202-CSRF` header. [`GET /me`](30-me.md) answers it as
`auth.csrf_token`. A write without it, or with another value, is `403` and
changes nothing:

```js
const me = (await (await fetch('/api/v3/me')).json()).data;
await fetch('/api/v3/aff-networks', {
  method: 'POST',
  headers: { 'Content-Type': 'application/json', 'X-P202-CSRF': me.auth.csrf_token },
  body: JSON.stringify({ aff_network_name: 'Spring offers' }),
});
```

- A request with an `Authorization` header is a key's, cookie or not: a
  wrong key is `401`, never answered by the session.
- The remember-me cookie is not read here; a browser holding only that
  signs in by opening a page first.
- `POST /connect/revoke` removes the key a request bears, and `POST
  /connect/licence-proof` answers for it, so from a session each is `400`.
- The cookie is the one PHP names by `session.name` (`PHPSESSID` by
  default). It is HttpOnly and SameSite Lax, so another site cannot send it
  with a write, and the token header is still required.

### API Key Scopes

A key may carry a **scope** that attenuates what it can do, independent of
the owning user's roles — an admin holding a `read` key still cannot write.
Keys without a stored scope are full-access (`*`), exactly as before scoping
existed.

Scope grammar (comma-separated tokens):

| Token | Grants |
| ----- | ------ |
| `*` | Everything (the default for keys created without a scope). |
| `read` | Every GET/HEAD endpoint. |
| `write` | Every endpoint (`write` implies `read` and `stage`). |
| `stage` | Staging writes for approval only (see [Staged Writes](#staged-writes)); implies neither reads nor writes. |
| `<area>:read` / `<area>:write` / `<area>:stage` | One route family; `<area>:write` implies `<area>:read` and `<area>:stage`. |

`read,stage` is the propose-only shape for an agent: it can read everything
and stage writes, but a person's key performs them.

Areas: `campaigns`, `setup`, `aff-networks`, `ppc-networks`, `ppc-accounts`,
`trackers`, `landing-pages`, `text-ads`, `forecast-events`, `clicks`,
`conversions`, `reports`, `spend-ledger`, `ltv`, `rotators`, `attribution`, `apps`, `users`,
`system`, `sync` (the `changes` and `audit` routes fall under `sync`),
`staged-changes`.

Enforcement is central: GET/HEAD requires `<area>:read`, everything else
`<area>:write` (`POST /sync/plan` counts as a read — it computes a diff
without applying it). `/capabilities`, `/versions`, and the API root stay
readable by any valid key so clients can discover what they may do. A denied
request returns `403` naming the required scope (see below). A scoped key
cannot mint a key broader than itself, and the legacy v1/v2 APIs refuse
scoped keys outright rather than over-granting. Requires the `scope` column
on `202_api_keys` (fresh installs have it; the 1.9.75 upgrade backfills it —
`features.api_key_scopes` in [capabilities](17-capabilities.md) reports
whether scoped keys can be minted).

#### A key without the scope

A key keeps the scope it was made with, and its scope cannot be changed. So
when a release lets an AI app's connection do more, every connection approved
before it is refused there until it is approved again. The refusal says which
scope is missing and what grants it, in its message and in fields:

```json
{
  "error": true,
  "message": "Insufficient API key scope for this operation: requires 'ppc-networks:write' (key has: campaigns:read). A key's scope cannot be changed: make a key whose scope includes 'ppc-networks:write' (POST /users/{id}/api-keys with a key that holds it, or a full-access key from My Account › Personal Settings › API keys) and use it instead.",
  "status": 403,
  "code": "insufficient_scope",
  "required_scope": "ppc-networks:write",
  "key_scope": "campaigns:read",
  "key_source": "api_key",
  "remedy": "A key's scope cannot be changed: make a key whose scope includes 'ppc-networks:write' (…) and use it instead."
}
```

| Field | Meaning |
| ----- | ------- |
| `code` | `insufficient_scope`: the key's scope, not the user's role, refused it |
| `required_scope` | The token the request needed (`text-ads:write`; `write` for a staged change whose area cannot be told) |
| `key_scope` | The key's own scope, comma-separated |
| `key_source` | `ai_connection` for a key an AI app's connection made (its label is `AI: <app> via mcp.prosper202.com`), `api_key` for any other, `unknown` when the key's row could not be read |
| `connect_access` | Unless `key_source` is `api_key`: the approval page's access to choose when connecting the AI app again (`read`, `propose` or `write`; never less than the connection has now), or `null` when no connection's key can hold the scope (users, system, sync) |
| `connect_customer_records` | Beside `connect_access`: `true` when the approval page's Advanced › "Also read my customers' records" must be ticked as well: the scope is Customer LTV's (`ltv:read`, which no connection gets unless the person approving ticks it), or the connection has them now and approving again should keep them |
| `remedy` | What grants it: for a connection, connect the AI app again and choose that access; for any other key, a new key whose scope includes the missing token; for `unknown`, both. The message ends with it |

The message keeps its first sentence as before, so a reader matching it still
matches. A refusal for the user's role (`Admin access required.`, a missing
permission) is a `403` with `error`, `message`, `status` and `code`
(`forbidden`) only.

### Role Permissions

A key acts as its user, and the user's **role** limits it as the web pages
limit that user — a scope can narrow a key further, never past its role:

| Routes | The role needs | As the page that does it |
| ------ | -------------- | ------------------------ |
| `/campaigns`, `/aff-networks`, `/ppc-networks`, `/ppc-accounts`, `/trackers`, `/landing-pages`, `/text-ads`, `/rotators` (and rotator rules): reads, `POST`/`PUT` and `bulk-upsert`; `GET /trackers/{id}/url`; the Mobile Apps reads (`GET /apps`, `/apps/{id}`, `/apps/skan-encodings…`, `/apps/{id}/store-link`, `/apps/{id}/integrity`) | `access_to_setup_section` | every Setup page (they are the only place these records are shown) |
| `DELETE` of each of those | its own `remove_*` — `remove_campaign`, `remove_campaign_category`, `remove_traffic_source`, `remove_traffic_source_account`, `remove_tracker`, `remove_landing_page`, `remove_text_ad`, `remove_rotator`, `remove_rotator_rule` — and `access_to_setup_section` | the Setup pages' remove buttons, `delete_tracker.php` |
| The Update routes (`/clicks/cpc`, `/conversions/subids…`, `/conversions/uploads`), and recording one conversion (`POST /conversions`) | `access_to_update_section`; deleting subids also `delete_individual_subids` | the Update section ([Update](26-update.md)) |
| `/privacy/export`, `/privacy/requests`; `/privacy/requests/dismiss`; `/privacy/delete` | `access_to_campaign_data`; dismissing and deleting also `access_to_update_section`, and deleting `delete_individual_subids` | the LTV customer pages, and Update › Delete Subids ([Privacy](34-privacy.md)) |
| Writing the spend ledger (`POST /spend-ledger`) | `access_to_update_section` | Update › CPC, which it stands in for ([Spend Ledger](29-spend-ledger.md)) |
| Removing one conversion (`DELETE /conversions/{id}`) | `delete_individual_subids` and `access_to_update_section` | Update › Delete Subids |
| Learning the ad fatigue report's settings now (`POST /reports/fatigue/learn`) | `access_to_update_section` and `access_to_campaign_data` | Update › CPC's write of account data, as the spend ledger ([Reports](11-reports.md)) |
| `/system/version`, `/db-stats`, `/cron`, `/errors`, `/dataengine`, `/metrics`, and the rest of Account › Settings (`/system/info`, `/diagnostics`, `/partitions`, `/release-notes`, `/login-log`, `/retention`, `/host-survey`, `/isp-lookup`, `/licence`, `/autocron`), and `/system/traffic-source-owners` (its repair also asks for a user who may act on both users, as Account › Users does) | Admin, and `access_to_settings` | Account › Settings |
| The Setup code and an account's pixels, reads included: `GET /landing-pages/{id}/code`, `POST /landing-pages/{id}/check`, `GET /conversions/postback-code`, `/ppc-accounts/{id}/pixels` | `access_to_setup_section` | Get LP Code, Postback / Pixel, Traffic Sources ([Setup](27-setup.md)) |
| A traffic source's custom variables, reads included: `/ppc-networks/{id}/variables` | `access_to_setup_section`; removing one also `remove_traffic_source` | Traffic Sources' variables dialog, which refuses a save that leaves a variable out for a role without the second |
| Goals, reads and `/goals/validate` and `/goals/evaluate` included: every `/goals` route | `access_to_setup_section`; a write to an app's or the account's goal (create, edit, archive, re-evaluate) also `manage_attribution_models` | Setup › Campaigns (a campaign's goals) and Setup › Mobile Apps (an app's) ([Goals](22-goals.md)) |
| Attribution reports and models | `view_attribution_reports`, `manage_attribution_models` | Attribution |

The check runs before the handler, so a `?dry_run=1` preview and a
`?staged=1` proposal are refused exactly as the write is, and a staged change
is applied with the applier's permissions. A refusal is `403` naming the
permission: `This account's role does not have the 'remove_campaign'
permission.` (`p202` adds a hint naming `p202 user role`). Forecast events
and LTV have no page that asks for a permission and are not gated by role
(keys still need their scopes).

**Campaign figures.** The reports (`/reports/…`, `/rotators/{id}/stats`), the
clicks (`/clicks`, `/clicks/{id}`, `/clicks/{id}/conversions`) and the
conversions (`GET /conversions…`) are open to every role, as Overview,
Analyze and Visitors are, but a role without `access_to_campaign_data` (the
seeded Campaign viewer and Publisher roles) reads them as those pages show
them: the absolute clicks, click-throughs, leads, income, cost and net — and
a click's or conversion's cost and payout — are `null`, the ratios (EPC, CPC,
conversion rate, ROI, CPA) are kept, and the answer carries `"masked": true`.
The pages print `?`; a number field holds `null` instead, so a client reads
"hidden" rather than a figure. `p202` notes it under a table and marks each
`--ndjson` line. The goal routes, which ask for Setup as well, mask their
money the same way: a campaign's `payout` for a goal, a definition's
`value.amount`, an outcome's `value`.

Until this, reads asked for no role: a Campaign viewer's key listed every
campaign with its URL and payout, read every report's money, and recorded and
deleted conversions. `RolePermissionTest` now requires every route to ask for
a permission, mask, or be listed with the reason it needs neither.

### Linked Records

A Setup record links only to the caller's own live records, as the Setup pages
require. `aff_network_id` on a campaign, `ppc_network_id` on a traffic source
account, `aff_campaign_id` on a landing page, `aff_campaign_id` and
`landing_page_id` on a text ad, and every id on a tracker (`aff_campaign_id`,
`ppc_account_id`, `landing_page_id`, `text_ad_id`, `rotator_id`) must name a
record of the key's user that has not been removed; otherwise the write is a
`422` whose `field_errors` names the field (`category 12 is not one of yours,
or it was removed (GET /aff-networks lists them)`). `0` means "none" for a link
the record may go without (a tracker's landing page, a text ad's campaign) and
is refused for one it requires (a campaign's category, a tracker's campaign) —
except where the Setup pages store none: an advanced landing page
(`landing_page_type: 1`, several offers) has `aff_campaign_id: 0`, and so
does a tracker that names a redirector (`rotator_id`) or an advanced landing
page, as Get Links stores them; a simple landing page, a direct link and a
simple landing page's link need their campaign. An update that re-sends the
value a record already holds is not checked again, so a record whose campaign
was removed since can still be saved; one that makes a record need a link it
holds as `0` (a redirector's tracker given `rotator_id: 0`, an advanced page
made simple) is a `422` naming it. In
`bulk-upsert`, a refused row is an `error` row carrying the same `field_errors`;
the other rows are written.

### Request Bodies

Every key of a request body is either written, or refused by name — never
ignored. The API used to skip a key it did not write and a `null`, and to cast
any number it was given, so a misspelled field, a field the endpoint does not
write, or a `null` meant to clear something answered `200`/`201` having done
less than asked. Each of these is now a `422` whose `field_errors` names the
field, and nothing is written:

- **A key that is not a field** of the resource: `"is not a field of campaigns
  (accepted: aff_campaign_name, …)"` — the message lists what the endpoint
  takes. Every endpoint that takes a body does this, not
  only the CRUD resources.
- **A read-only field** (the record's id, `user_id`, a public id such as
  `aff_campaign_id_public` or `landing_page_id_public`, a registration's
  `app_token`, …): accepted on an update only with the value the record
  already holds, so a body read with `GET` can be sent back whole; any other
  value is refused (`"is read-only: …"`), and on a create every read-only
  field is (`"is set by the server: omit it when creating"`).
- **`version` / `etag`** in a body say which read of the record it came from.
  On an update they must be the record's current ones; a body read before
  another write is a `409` `Version mismatch`, as an `If-Match` header with
  that etag would be — written back whole, it would undo the other write.
  Re-read the record, or send only the fields to change.
- **`null`** clears a field whose column can hold NULL (a campaign's
  `aff_campaign_url_2`…`_5`, a tracker's `click_cpc`/`click_cpa`, a
  forecast event's `end_date`, `tags`, `notes`, …) and is refused for one that
  cannot (`"cannot be null: send a value, or omit it …"`). Leaving a key out
  leaves the field as it is.
- **Whole numbers** (`integer` fields) are a JSON integer, an integral JSON
  number (`5.0`), or a string of digits with an optional sign (`"42"`,
  `"-3"`), within the column's range (an id column holds 0–16777215).
  `"1.5"`, `"1e3"`, `" 7"`, `true` and a 20-digit string are refused; they
  were stored as 1, 1000, 7, 1 and 9223372036854775807. Every refusal names
  the range, whatever was wrong with the value (`"Field 'lead_days' must be a
  whole number from -2147483648 to 2147483647"`).
- **Decimals** are a finite JSON number or numeric string within the column's
  range (`aff_campaign_payout` holds up to 999999.99); `"1e400"` is refused,
  and the refusal names the range.
- **Strings** are a JSON string (a JSON integer is taken as its digits) no
  longer than the field's limit, which is the column's own (names of
  categories, traffic sources and their accounts and campaigns hold 50
  characters; landing-page URLs 255). A bool, a fraction, a list or an
  object is refused.

`bulk-upsert` holds each row to the same rules: a row naming an existing
record is an update, one that changes nothing (only its id, or read-only
values the record holds) is `skipped`, and a refused row is an `error` row
with `field_errors`. `id` there is the endpoint's own lookup key (an alias for
the resource's primary key) and is not written; an id that names no record of
yours is the lookup key of a create, and the row is created with an id of its
own. The body is a list of rows or `{"rows": [...]}`; any other key is
refused.

The rows are written up to 100 at a time, each hundred in one transaction. A
row that fails is undone on its own and answered `error`; the rest are stored.
A deadlock with another write rolls the whole hundred back, so it is written
again from the start, up to three more times; if it still cannot be, every row
of it is answered `error` with `"retryable": true` (counted in
`summary.retryable`), none of it is stored, and the next hundred is written. A
lock wait timeout is answered the same way at once, since each attempt would
wait it out again, and so is a database failure after an earlier hundred was
stored; the rows after either are not attempted and are answered `retryable`
too. Send those rows again under a new `Idempotency-Key`, since the one you
sent replays this answer. A failure before any row was stored is a `500`, and
the key is not spent.

The key is taken before the first row is written, so the same batch sent again
never stores a row twice, whatever happened to the first request:

| The first request | The same rows under the same key |
| ----------------- | -------------------------------- |
| Is still running (its client timed out, or the two were sent together) | `409` `idempotency_in_flight`. Wait, then send it again for the answer |
| Finished, with every row stored or only some | Its answer, with `"idempotent_replay": true`. Rows answered `retryable` go under a new key |
| Failed before any row was stored | Runs as a new request |
| Stored rows, and could not record its answer (a `500` `write_committed`) | `409` `idempotency_indeterminate`. Read the records, then send the missing rows under a new key |
| Died part-way (the server stopped, or the process was killed) | `409` `idempotency_in_flight` for up to five minutes, then `409` `idempotency_indeterminate`, as above |

A hundred whose commit (or rollback) the database did not confirm may or may
not be stored: each row it wrote is answered `error` with `"unconfirmed": true`
(counted in `summary.unconfirmed`), never `retryable`, a row it skipped or
refused keeps its answer, and the rows after it are not attempted. Look the
unconfirmed rows up before sending them again, since a create stored already
would be stored twice.

`p202 import`, `p202 sync` and the server-side sync jobs leave out the fields
a write must not carry (ids, owner, public ids, `version`/`etag`, a
redirector's rules) when they build a body from another record.

## Common Headers

| Header | Direction | Description |
| ------ | --------- | ----------- |
| `Authorization: Bearer <key>` | Request | Required for authenticated endpoints, except from a signed-in session on the same origin. |
| `X-P202-CSRF: <token>` | Request | Required on every method but GET and HEAD from a signed-in session: the session's token, which `GET /me` answers as `auth.csrf_token`. |
| `X-P202-API-Version` | Request | Optional version negotiation; defaults to `v3` if omitted. |
| `X-P202-API-Version-Resolved: v3` | Response | Always present; reports the resolved API version. |
| `Idempotency-Key: <string>` | Request | Required for bulk-upsert operations ([what a retry gets](#request-bodies)). Optional on single POST creates (CRUD entities, conversions, rotators + rules, attribution models + exports, users) and on sync jobs: a retry of the same request replays the recorded response (`idempotent_replay: true` in the body) instead of creating a duplicate. A key is scoped to the caller and identifies one request, so reusing it for anything else — a changed body, or a different endpoint — is refused with `422`; mint a new key for a different create. A retry sent while the first request is still running gets `409`; if the first request died outright without recording a response, whether it created the record is unknown, so the key is spent — later retries get `409` telling you to check state and use a new key rather than risking a duplicate. Not honored on API-key creation (secret responses are never stored) or LTV writes (they have their own upsert/dedup semantics). |
| `If-Match: <etag>` | Request | Optional optimistic concurrency on updates. |

## Delete Dry-Run

Every operator-surface DELETE accepts `?dry_run=1` and then returns `200`
with a preview of what the delete would remove — the record, whether the
delete is `soft` or `hard`, and cascade counts — without removing anything:

```json
{
  "data": {
    "dry_run": true,
    "action": "delete",
    "resource": "rotators",
    "mode": "hard",
    "record": { "id": 3, "name": "Geo Split", "rules": [ ... ] },
    "cascade": [
      { "resource": "rotator-rules", "count": 2 },
      { "resource": "rotator-rule-criteria", "count": 3 },
      { "resource": "rotator-rule-redirects", "count": 4 }
    ]
  }
}
```

Covered: the CRUD entities, conversions, rotators and their rules,
attribution models and exports, apps and SKAN encodings, goals, users, API
keys, role assignments, and the LTV deletes — a customer's erasure (`action:
erase`, `mode: anonymize`, with what it deletes and what it keeps per table),
customer aliases, companies (with `refused` naming why a company with
customers attached would not delete), custom fields (with the values that go
with them), webhooks (with their queued deliveries) and integrations. The
parameter is fail-closed: an endpoint without a preview rejects `dry_run`
with `422` instead of falling through to the real delete,
and an unrecognized `dry_run` value (anything other than `1/true/yes` or
`0/false/no`) is a `422`, never a delete. `features.delete_dry_run` in
[capabilities](17-capabilities.md) advertises support.

A `POST`, `PUT` or `PATCH` previews with `?dry_run=1` only where the route
has a preview: the Update routes (`/clicks/cpc`, `/conversions/subids`,
`…/subids/delete`, `…/subids/reset`, `/conversions/uploads`, see
[Update](26-update.md)), `POST /campaigns/{id}/clone` and
`POST /campaigns/setup` (see [Campaigns](02-campaigns.md)), and
`POST /system/retention/delete-before`. Every other write refuses it —
`422`, `field_errors.dry_run`: `This route has no preview; remove dry_run to
perform the write.` — and writes nothing, as a DELETE without a preview does; `dry_run` with `staged` is a `422` on any
write. The parameter used to be read on a DELETE alone, so on any other
write it was ignored and the write ran: `PUT /system/retention?dry_run=1`
changed the setting it was meant to preview.

## Staged Writes

The model proposes; a person applies. `?staged=1` on an operator-surface
write (the CRUD entities, conversions, rotators and rules, attribution
models and exports, users, roles, preferences, review plan deletes, an
upload's undo, LTV customer and company merges, and the LTV offer pools — no
other LTV write, not bulk-upsert)
records the operation as a **staged change** with a server-issued id instead
of executing it, returning `202`:

```json
{
  "data": {
    "change_id": "chg_9f2c4e1a0b7d653e8a1f0c2d4",
    "status": "staged",
    "method": "DELETE",
    "path": "/campaigns/42",
    "payload": {},
    "resource_area": "campaigns",
    "preview": { "dry_run": true, "record": { "...": "..." }, "cascade": [] },
    "created_by": 1,
    "expires_at_epoch": 1767312000
  }
}
```

Staged DELETEs embed their dry-run preview when one is available, and so does
sending everyone to a split test's winner. Staging
runs the route's role checks first, exactly as the write and a dry run do:
a key whose role the route refuses (an attribution route without
`view_attribution_reports`, for instance) gets that route's `403` and
nothing is recorded. A check the delete itself makes (`requireAdmin` on a
user delete, `manage_attribution_models` on a model delete) gates only the
preview: a proposer without it records the change with `"preview": null`
for someone who holds it to apply. A staged campaign clone or campaign setup
embeds its dry-run preview too; from a key that may not read campaigns it is
`"preview": null`. The lifecycle endpoints:

| Method | Path | Scope | Description |
| ------ | ---- | ----- | ----------- |
| `GET` | `/staged-changes` | `staged-changes:read` | Your staged changes (`?status=`, `?all=1` for every user's — admin only) |
| `GET` | `/staged-changes/{id}` | `staged-changes:read` | One change, payload and preview included |
| `GET` | `/staged-changes/{id}/review` | `staged-changes:read` and the area's read scope | The change in words against its record now: who proposed it, each field's value now and as it would be stored, what else it does, and `shown` |
| `POST` | `/staged-changes/{id}/apply` | the write scope of the change's area (e.g. `campaigns:write`) | Perform the recorded write, as the user who proposed it; `{"shown": …}` refuses it if what the review showed has changed |
| `POST` | `/staged-changes/{id}/discard` | the write scope of the change's area, or its stage scope from the key that staged it | End the proposal without performing it |

The contract, in the terms of Anthropic's commerce-agents reference:

- **Server-issued ids.** Change ids come only from staging or the list
  endpoints; malformed ids are rejected before lookup.
- **Guards re-check at apply.** Applying re-dispatches the recorded write
  through the real route — validation, route authorization, and scope
  checks re-run against *current* state and the **applier's** credentials.
  Staging authorizes nothing: a non-admin can stage a user delete, but only
  an admin's apply performs it.
- **An approval of what was shown.** `GET /staged-changes/{id}/review`
  answers `shown`, a digest of the change and of the record as it read then.
  An apply that sends it back is refused with `409` and `details.reason`
  `changed_since_shown` when either has moved on, and the change stays
  staged: read the review again and decide again. An apply without it is
  not compared. Approvals that send it take turns; a
  write made some other way can still land between the comparison and the
  write.
- **What the review shows.** Each field's value as it would be stored, by
  the code that stores it: `requested` is what was sent where the two
  differ (a payout of `7.999` is stored as `8`), and `sent` is false for a
  field the write sets without being sent it. `note` says what it does
  outside the record, such as a default taken over or a user signed out,
  and `refused` why it would be refused as things stand. ChatGPT Ads and
  Maxx values are shown as sent: they decide what they store.
- **Propose-only keys.** Staging a write requires `<area>:stage`, which the
  `stage` scope grants without any write access — so an agent key can be
  physically incapable of the write it proposes.
- **One apply.** The staged→applied transition is atomic; a concurrent
  second apply gets `409`. An apply that fails *before* its write returns the
  change to `staged` with `last_error` recorded (as a role without campaign
  data reads it, whoever applied it), so it can be corrected or
  discarded; one that fails *after* its write landed does not, because
  applying it again would perform the write twice — it is closed as
  `apply_interrupted` like the case below. An apply whose process dies
  mid-dispatch is the third case: the claim is taken before
  the write and resolved after it, so the record cannot say whether the
  write landed. After 15 minutes such a change is closed as
  `apply_interrupted` — never re-dispatched (that could duplicate a create
  that did land) and never discarded (that would file an audit record saying
  an executed write was abandoned). Check state, then stage it again.
- **No secrets in the ledger.** A staged change is stored as JSON and shown
  to every reviewer, so a write carrying a credential is refused at staging
  time rather than silently redacted — a redacted proposal could not be
  applied faithfully. A payload key counts as a credential when it matches a
  known name (`user_pass`, `api_key`, `token`, …) *or contains* one of
  `api_key`, `apikey`, `password`, `passwd`, `secret`, `token`,
  `private_key`, `webhook`, `credential` — so `ipqs_api_key`,
  `user_slack_incoming_webhook`, and `webhook_url` are refused too, even
  though none of them matches a bare name. Paths that *are* the credential
  are refused on the same grounds: `DELETE /users/{id}/api-keys/{key}`
  addresses the key by its own value, so it cannot be staged. A person
  performs those writes directly.
- **Expiry.** Changes expire (24h by default;
  `P202_STAGED_CHANGE_TTL_SECONDS` overrides) so a stale proposal cannot
  fire against a world that moved on. Applied and discarded changes remain
  listed as the audit trail, actor-stamped, and are pruned oldest-first past
  a per-user cap — as are expired proposals, which are equally unusable and
  would otherwise grow the ledger without bound.
- **A bounded queue.** Pruning only reclaims records that are finished or
  expired, so the *live* queue is capped separately: past 1000 proposals
  awaiting a decision (`P202_STAGED_CHANGE_MAX_PENDING` overrides), staging
  returns `409` naming what to resolve first. Without it a propose-only key
  could grow one user's ledger for a whole TTL, and every later stage and
  list has to read and rewrite that file.
- **An AI agent's removal always waits.** From 1.9.80 an AI app's delete,
  merge or undo never runs by itself, whatever its key may write and whether
  or not [AI agent limits](32-agent-guard.md) are on. Sent without `staged=1`
  it is a `403` with code `person_approval_required` and nothing is removed;
  sent with it, it is recorded here. The agent cannot apply a change that
  removes, its own or anyone's: that is the same `403`, and the change stays
  `staged`. It may still apply one that only creates or changes, and discard.
  - *An agent* is a key made by connecting an AI app (labelled `AI: …`), or a
    request with an `X-P202-Agent` header, which `p202 mcp` sends with every
    write. The header only takes access away. A key whose kind cannot be read
    counts as one. A person signed in on the pages does not.
  - *A removal* is every `DELETE`, and the writes [AI agent
    limits](32-agent-guard.md) check as a delete. A redirector's rule set
    waits only when it leaves out a rule the redirector has, and
    `PUT /ltv/offer-pools` only when it leaves out a pool or an offer rule the
    account has. The change's `preview.removes` lists what goes, and applying
    it removes nothing else: a rule or a pool added since is a `409`. A rule
    that stays but gets fewer destinations is an edit, and runs.
  - A removal that cannot be staged (deleting clicks or subids, erasing an LTV
    customer, deleting a visitor's data, an API key named by the key rather than
    its ref, automatic deletion, how long the audit log keeps its lines, a sync that prunes, a
    destination, an ad connection) is refused with `details.stageable` `false`: a person does it.
  - A person approves it on Account › Proposed changes, which shows what goes, or
    with `p202 change apply`. Each record is its own proposal; `p202 change apply
    <id> <id> …` approves several with one answer.
  - *A script is not held.* A key you made yourself deletes as before, and so
    does an agent that runs `p202 … --force` or `curl` in a shell with such a
    key, since the install cannot tell the two apart. Give that agent a key
    with the scope `read,stage`, which can propose a delete and neither run nor
    apply one, and keep your full-access key off the machine it works on.
- **Fail-closed.** `staged=1` on a write outside the allowlist is a `422`,
  never a silent immediate write; `staged` and `dry_run` together are a
  `422`.

`features.staged_writes` in [capabilities](17-capabilities.md) advertises
support. On the CLI, the global `--staged` flag stages any write command
and `p202 change list|show|apply|discard` is the approval surface. In the
web pages it is Account › Proposed changes, through these same endpoints.

The page also holds a setting, off by default, to be told when a change is
proposed: by Slack, Telegram and email, whichever the Money-loss alerts settings have
on. Several proposals in a short time make one notice. Its link opens the
first change on the page once you are signed in; it approves nothing, works
only for the user it was sent to, and ends when the change expires. Only a
proposal sent with an API key makes a notice.

## Standard Response Format

The envelope fields below (full `pagination` metadata, and `version`/`etag` on single resources) apply to standard CRUD resources served by the generic controller. Some endpoints (for example, attribution models) return a simpler shape and may omit `cursor`/`total` pagination or the `version`/`etag` fields.

### List Response

```json
{
  "data": [ { ... }, { ... } ],
  "truncated": true,
  "pagination": {
    "total": 142,
    "limit": 50,
    "offset": 0,
    "cursor": "<opaque: the next page>",
    "cursor_expires_at": 1795497200
  }
}
```

Every endpoint that takes `offset` answers `truncated`, the list endpoints
and the paged reports alike: `true` when rows remain after the page, `false`
on the last page, including a page of exactly the rows that remain. Read on
with `offset` plus `limit` (or the `cursor`, which is handed out exactly when
`truncated` is `true`) until it is `false`, and check it before summing or
ranking the rows of one page. The server reads one row past the page to know;
`total` is a separate count, which rows written or removed between two pages
can make disagree with them. Servers from before `truncated` was added say
nothing about the rows after a page.

### Filtering a List

The standard CRUD lists take `filter[<field>]=<value>` for any field the
resource declares, its id included (`GET /campaigns?filter[aff_network_id]=3`,
`GET /campaigns?filter[aff_campaign_id_public]=148`); several filters must all
match. A filter the list cannot apply is a `422` naming it — a field the
resource does not have, text for a whole-number field, a list instead of one
value — never an unfiltered answer: a misspelled filter used to return every
row with a `200`.

### Whole-number query parameters

`limit`, `offset`, `cursor_ttl`, `updated_since`, `deleted_since`,
`from_epoch`/`to_epoch`, and the LTV reads' `days` and `months` take a whole
number within the range the endpoint documents (a list's `limit` is 1–500,
`offset` 0 or more, `cursor_ttl` 60–86400 seconds; the times are unix
seconds). Anything else is a `422` naming the parameter and its range:
`limit=1000`, `limit=abc`, `offset=-1`, `updated_since=2026-10-01`. Absent or
empty is the default. These used to be cast and clamped, so `limit=1000`
answered 500 rows that read as all of them and `updated_since=yesterday`
answered every row.

A whole number is not enough for the time filters on a list: `updated_since`
filters only a list whose records keep an update time — forecast events do
(`updated_at`) — and every Setup list (`/campaigns`, `/aff-networks`,
`/ppc-networks`, `/ppc-accounts`, `/trackers`, `/landing-pages`,
`/text-ads`) refuses it with a `422` naming it, since its records keep none;
`deleted_since` is refused on every list, which answers live records only.
`GET /changes/{entity}` (Admin, `sync:read`) takes both, over the changes
made through this API. They used to answer `500` on every list (a column probe
no server prepares). A sync job takes no `updated_since` either (`422`
naming it); `"incremental": true` skips the records unchanged since the
pair's last sync, and every re-sync after the first used to fail on this.

### Ids in the path

An id in a path (`/campaigns/{id}`, `/rotators/{id}/rules/{ruleId}`, …) is
the digits of a positive whole number, nothing else: `/campaigns/1e3`,
`/trackers/12x`, `/campaigns/0` and `/campaigns/012` are `404` with `Not
found: "1e3" is not an id`, the same status as an id no record has. They were
read as a cast reads them, so `DELETE /campaigns/2e0` deleted campaign 2 and
`PUT /trackers/12x` changed tracker 12. The ids that are strings — a sync
job's, a staged change's, an API key, an install's uuid, a subscription's
external id — are taken as sent.

### Single Resource

```json
{
  "data": {
    "id": 1,
    "field": "value",
    "version": "<hash>",
    "etag": "<string>"
  }
}
```

### Create (201 Created)

```json
{
  "_status": 201,
  "data": { ... }
}
```

### Delete (204 No Content)

Empty response body.

### Error Response

```json
{
  "error": true,
  "message": "Descriptive error message",
  "status": 422,
  "code": "validation_failed",
  "field_errors": {
    "field_name": "Validation message"
  }
}
```

Every `4xx` and `5xx` carries `code`, a stable name for what went wrong:
`version_conflict` for an update made on an older read, `name_taken` when
another record has the name, `idempotency_key_reused`, `upgrade_pending` when
the database is behind the code, and so on. A program decides on `code`, never
on `message`, whose wording can change. The list, with each code's status and
meaning, is the Errors section of `docs/openapi.yaml` (the `Error` schema's
`code` enum). Codes are only ever added; treat one you do not know as the
generic code of its status (`conflict` for a 409, `server_error` for a 500).

A `403` for the key's scope adds `code`, `required_scope`, `key_scope`,
`key_source`, `remedy` and, for an AI connection, `connect_access` and
`connect_customer_records`
([A key without the scope](#a-key-without-the-scope)).

## Status Codes

| Code | Meaning |
| ---- | ------- |
| 200 | Success |
| 201 | Created (POST) |
| 202 | Accepted (async operations like sync jobs) |
| 204 | No Content (DELETE) |
| 400 | Bad Request |
| 401 | Unauthorized (missing or invalid API key) |
| 403 | Forbidden: the key's scope (`code: insufficient_scope`, naming the scope and what grants it; see [A key without the scope](#a-key-without-the-scope)) or the user's role |
| 409 | Conflict (version/etag mismatch on update: an `If-Match` header, or a body's `version`/`etag`) |
| 422 | Unprocessable Entity (validation errors) |
| 429 | Too Many Requests (rate limit exceeded) |
| 500 | Internal Server Error (the cause is in the server's error log, not the answer) |
| 502 | Bad Gateway: an ad platform this install had to ask (OpenAI's Advertiser API) answered something its API does not document. `details.upstream` names it and `details.reason` is `unreadable_answer`; nothing the request sent was judged ([ad connections](28-ad-connections.md#when-openai-cannot-be-asked)) |
| 503 | Service Unavailable: the database cannot be reached, or the install's files are newer than its database. In the second case the message says so, naming both versions (`the database needs an upgrade: its schema is version 1.9.78 and this code is version 1.9.79. …`), and an admin runs the upgrade at `202-config/upgrade.php`. A database that an earlier build of this version set up is answered the same way (`… an earlier build of version 1.9.80 set it up, and the version has changed its schema since. …`). Between deploying the files and running the upgrade, a request that touches what the upgrade adds fails this way; the rest answer as usual, and `GET /system/health` still answers healthy. The app intakes (`POST /apps/installs`, its events, the Apple postback endpoints) answer the same 503, which their SDK and devices retry like any 5xx. A write made before the failure keeps its 500 saying the record exists, because a retry would make a second one. The legacy v1/v2 report API answers the same 503 in its `msg`. An ad platform that could not be reached is a 503 too, with `Retry-After` and `details.upstream` naming it (`details.reason` `unreachable`); its rate limit is a 429 with `details.reason` `rate_limited` ([ad connections](28-ad-connections.md#when-openai-cannot-be-asked)). |

## Request Ids

Every answer carries an `X-P202-Request-Id` header. Send the header to choose
the id: 8 to 64 characters of letters, digits, `.`, `_` and `-`, starting with
a letter or digit. Anything else is replaced by one the server makes.

A request that sent the header leaves one line in the server's PHP error log
when it ends, however it was answered:

```text
p202 api request id=8a5a0ea6b6141fb5d3e4595cc150dc7a method=GET route=/campaigns/12 status=200 user=1 key=apikey:6cab11ec2fe52b7b ms=35
```

`route` leaves out the query string and every value that is not a number;
before a route matched it is the first path segment (`/campaigns/...`), or
`-`. `key` is a digest of the API key, the one a conversion's source names, and
`-` when no key was accepted. A 5xx answer's log entry names its request's id
whether or not one was sent.

The `p202` CLI sends one id per command, `p202 mcp` and the hosted MCP server
one per tool call, so one search of the log finds everything a call asked for
([Errors](../cli/10-go-cli.md#errors)). The id is a label the caller chose: it
need not be unique, and nothing is decided by it.

## Rate Limits

- Sync operations: **30 requests per minute** (per user)
- Bulk-upsert operations: **60 requests per minute** (per user)
- Google Ads reads of a destination (`/destinations/{id}/google-ads/…`):
  **10 requests per minute** (per user)
- Landing page checks (`POST /landing-pages/{id}/check`): **10 pages fetched
  per minute** (per API key, counted by the key the request authenticated
  with). A page checked in the last 30 seconds is answered from that check
  (`fetched: false`), which fetches nothing and is not counted
  ([Setup](27-setup.md))

Each is a fixed one-minute window that starts at the first request in it, so
up to twice the number can pass across the end of one window and the start
of the next. Past a limit the answer is a `429` with a `Retry-After` header
and `retry_after_seconds` in the body; nothing was done, and the same
request succeeds after that many seconds. The Go CLI exits 7
(`rate_limited`) for it.

## Server-Side State

Idempotency records, staged changes, sync jobs and their audit, sync
manifests, rate-limit buckets and metrics live in a directory on the server,
not in the database: `install-<install>` inside `P202_SERVER_STATE_DIR` when
it is set, otherwise `p202-api-v3-state-<database>-<install>` in the system
temp directory. `<install>` is a hash of the install's id, so a database
installed again keeps none of its predecessor's, and `<database>` a hash of
the database host and name, so two instances on one host keep their own. A
process that builds the state without the configuration in scope (no
`$dbname`) and without `P202_SERVER_STATE_DIR` is refused; before 1.9.80 it
used `p202-api-v3-state-unscoped`, one directory every such process on the
host shared, whichever install or test run it was.

**The install's id** is 32 random bytes the installer stores in
`202_deployment_secrets` (`secret_name` `install_id`); the upgrade to 1.9.79
gives an existing install one, and so does its first API request when the
files are deployed before the upgrade runs. It is read from the database
whenever the API uses its state, `P202_SERVER_STATE_DIR` or not. When it
cannot be read the API answers `500` (`503` while the upgrade is pending) and
the log says why; it never falls back to a directory named by the database
alone, nor to `P202_SERVER_STATE_DIR` itself: those are the names a
reinstalled database shared with the install before it.

**The pre-1.9.75 shared directory (`p202-api-v3-state`, no hash) is never
adopted.** An instance with no directory of its own used to rename it into
place, and nothing in it says which install wrote it: another install's
recorded `Idempotency-Key` replayed its response here and executed nothing,
and its staged changes were listed here to apply against this database. It
is left where it is, and the server log names it once a process ("… is not
adopted …") with the directory this instance uses. If it really holds this
install's own staged changes and sync jobs (an upgrade from before 1.9.75),
move it to that directory before the next request. (Pointing
`P202_SERVER_STATE_DIR` at it no longer reads it: the install's own directory
inside is what is read.)

**Reinstalling into a database of the same name on the same host starts
with an empty directory.** Before 1.9.79 the directory was named by the
database alone, so the new install took the old one's: a create sent under
an `Idempotency-Key` the old install had answered was answered `201` with the
old record and created nothing, and the old install's staged changes were
listed to the new install's users and could be applied to its database. The
earlier directory — the one named by the database alone
(`p202-api-v3-state-<database>`, from before the upgrade to 1.9.79), or an
earlier install's — is left where it is and never read; the server log names
each once, when the install makes its own ("the API state directory … is
not used: …"). If it holds this install's own
staged changes or sync jobs from before the upgrade, copy what it holds into
the directory the log names; otherwise remove it (`rm -r` it, as the server's
user).

**Under `P202_SERVER_STATE_DIR` each install has a directory of its own**,
`install-<install>`, made (mode `0700`) by the first request that needs it.
(On the Coolify stack that directory is the `api_state` volume.) Before
1.9.79 the directory was used as named, for whichever install was there, so a
database installed again under it read the old install's records as its own,
as the temp-dir default did. What an earlier version wrote at the directory's
top level (`idempotency/`, `staged_changes/`, `jobs/` and the rest), and
another install's `install-…` directory, are left where they are and never
read; the server log names them once, when the install makes its own ("the
API state in … is not used: …", "the API state directory … is not used: …").
After an upgrade to 1.9.79, if the top level holds this install's own staged
changes or sync jobs, copy what it holds into the directory the log names;
then remove what is at the top level. Anything else you keep in the directory
is left alone and not mentioned. An `install-…` directory another database
sharing `P202_SERVER_STATE_DIR` uses is that database's: remove one only when
no install uses it.

The install's directory is used only when it is a real directory (not a
symbolic link) owned by the process's own user that its group and others
cannot write, so the web server and the CLI worker that reads the state
(`202-cronjobs/sync-worker.php`) run as one user; a directory shared between
two users through its group is refused. Unlike the temp dir there is no
alternative to take: the API answers `500` and the log names the directory
and why ("… is not used: it is owned by uid …"). A process running as root
does not make it in a `P202_SERVER_STATE_DIR` another user owns, where the
web server's user could not use it: run CLI workers as the web server's
user.

**Restoring the database from a backup keeps its install id**, and so the
directory it names, which still holds what the API recorded after the backup
was taken. The API tells them apart on its own: every idempotency record,
staged change, sync job, sync manifest and change-feed entry is stamped with
a counter the database keeps (`api_state_epoch` in `202_deployment_secrets`),
and a restored database has the counter the backup had. On the first request
that uses that state after a restore, the records stamped past the
database's counter are moved to `restored-<time>-<random>/` inside the
install's directory and are not used, and the error log names it: a create
retried under an `Idempotency-Key` recorded after the backup is made again
rather than answered as done, and a staged change proposed or applied after
it is no longer listed. Records from before the backup stay, so a create the
restored database has is still answered as done. Settings shows a notice
with how many records of each kind were set aside, where, and until when;
it stays until an administrator dismisses it. A `restored-*` directory is
kept for 30 days and then removed. The change feed keeps counting,
so a cursor never goes back; a client that read entries after the backup
should resync. A record written inside a database transaction carries the
counter as it was, and a restore to that same point does not set it aside.

**The temp-dir default is used only when the server's own user owns it
alone.** Before 1.9.79 its name could be worked out from the database host
and name, and the temp dir is anyone's, so another local user could make it
first and put
records in it: a planted `Idempotency-Key` record replayed its response (and
created nothing), and a planted staged change was listed to apply. The
directory is now used only when it is a real directory (not a symbolic link)
owned by the process's own user that its group and others cannot write.
Otherwise the server uses the first of `<directory>.1` to `<directory>.3` that
is (making it, mode `0700`, when absent), and the server log names the
refused directory and why ("… is not used: it is owned by uid …"). When none
can be used the API answers `500` and the log says so; a process running as
root never takes an alternative (it cannot tell the web server's user from
anyone else, and a directory of its own would be one the web tier never
reads), so run CLI workers such as `202-cronjobs/sync-worker.php` as the web
server's user. `P202_SERVER_STATE_DIR` itself is the operator's, and not
checked: put it where only the server's user can write.

## Resource Endpoints Overview

| Resource | Endpoints | Documentation |
| -------- | --------- | ------------- |
| Campaigns | CRUD + bulk-upsert | [Campaigns](02-campaigns.md) |
| Networks | CRUD + bulk-upsert | [Networks](03-affiliate-networks.md) |
| PPC Networks | CRUD + bulk-upsert | [PPC Networks](04-ppc-networks.md) |
| PPC Accounts | CRUD + bulk-upsert | [PPC Accounts](05-ppc-accounts.md) |
| Trackers | CRUD + bulk-upsert + URL generation | [Trackers](06-trackers.md) |
| Landing Pages | CRUD | [Landing Pages](07-landing-pages.md) |
| Text Ads | CRUD | [Text Ads](08-text-ads.md) |
| Clicks | Read-only (list + detail) | [Clicks](09-clicks.md) |
| Conversions | List, get, create, delete | [Conversions](10-conversions.md) |
| Update | Past clicks' CPC, mark/delete/reset subids, revenue report upload (with `?dry_run=1`) | [Update](26-update.md) |
| Privacy | One person's data: export, delete (with `?dry_run=1`), and the record of requests, with those to dismiss | [Privacy](34-privacy.md) |
| Setup | Landing-page code, conversion pixels and postback URLs, a traffic source's custom variables, an account's pixels | [Setup](27-setup.md) |
| Reports | Summary, breakdown, timeseries, daypart, weekpart | [Reports](11-reports.md) |
| Review Plans | Saved report checks with action points, run on a schedule and on request (delete with `?dry_run=1`) | [Review Plans](32-review-plans.md) |
| Learning | Settings learned from the account's own data, used only where they beat the expert default on past results: list, refresh, hold, release | [Learning](33-learning.md) |
| Extensions | Other publishers' services on the account: check, install, activate, configure, upgrade, roll back, uninstall (with `?dry_run=1`) | [Extensions](34-extensions.md) |
| Agent Journal | What agents proposed, changed and tried: write, find by status, date or word, export (delete with `?dry_run=1`) | [Agent Journal](37-agent-journal.md) |
| Referral | Signed tokens on links, claims, merchants' receipts, the hash-chained event ledger and the key registry | [Referral](36-referral.md) |
| Spend Ledger | What each ad platform billed per ad per hour: write (with `?dry_run=1`) and read | [Spend Ledger](29-spend-ledger.md) |
| Maxx | The landing page optimizer's sites and experiments: create, edit, publish, pause, read stats (with `?dry_run=1`) | [Maxx](31-maxx.md) |
| Rotators | CRUD + nested rules, criteria, redirects | [Rotators](12-rotators.md) |
| Attribution | Models, snapshots, exports | [Attribution](13-attribution.md) |
| LTV | Customers, revenue, subscriptions, products, custom fields, companies, webhooks; LTV reads (summary, cohorts, MRR, predict, ABM) | [LTV](20-ltv.md) |
| Apps | The app registry (iOS and Android), Apple SKAdNetwork and AdAttributionKit postbacks, SKAN encodings, report | [App measurement](19-app-measurement.md) |
| Forecast Events | CRUD + bulk-upsert | [Forecast Events](18-forecast-events.md) |
| Users | CRUD + roles, API keys, preferences | [Users](14-users.md) |
| System | Health, version, cron, errors, metrics, db-stats | [System](15-system.md) |
| Sync | Jobs, planning, change feed, audit | [Sync](16-sync.md) |
| Audit log | Who changed what, when and from where: list, export by cursor, check that nothing was altered, how long entries are kept | [Audit log](35-audit.md) |
| Capabilities | Version and feature discovery | [Capabilities](17-capabilities.md) |
| Me | Who is signed in: user, account, roles, permissions and flags, switches, install version | [Me](30-me.md) |
| Attention | What needs attention on your account (alerts, postback problems, losing campaigns), dismissed and restored by item | [Attention](34-attention.md) |
| App sign-in | An app on a person's computer gets its own API key with one approval in the browser | [Signing an app in](35-app-sign-in.md) |
| AI agent limits | Spend caps, step limits, approval rules, kill switch and log for the writes an AI agent makes with a key; a check before a change made elsewhere | [AI agent limits](32-agent-guard.md) |
| Edge | Clicks an edge in front of the install redirected, sent in batches with the edge's own key; the key, its rotation and the clicks refused | [Edge](34-edge.md) |

## Discovery Endpoints (No Auth Required)

### GET /connect/app

Answers `{"data": {"app_sign_in": 1, "approval_path": "202-account/connect-app.php"}}`
on an install that signs apps in ([Signing an app in](35-app-sign-in.md)).

### GET /versions

Returns supported API versions.

### GET /system/health

Returns system health status, without authentication:

```json
{
  "data": {
    "status": "healthy",
    "timestamp": 1709942400,
    "api_version": "v3",
    "geoip_database": { "state": "current", "built_at": 1792500000, "built_on": "2026-10-20", "age_days": 3, "stale_after_days": 30 },
    "unsaved_click_redirects": { "state": "ok" },
    "warnings": []
  }
}
```

`unsaved_click_redirects.state` is `warning` when clicks were redirected
without being saved in the past 7 days because the database refused the
connection, or when the web server cannot count them; the count and its times
are on the authenticated `GET /system/info` ([System](15-system.md#install-details)).
A warning adds a sentence to `warnings` and leaves `status` `healthy`.

## Legacy API (v1)

The legacy v1 reports API (`/api/v1/reports/`) is still available for backward compatibility but is deprecated. New integrations should use the v3 API. See [Legacy API](99-legacy-api.md) for v1 documentation.
