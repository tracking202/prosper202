# Maxx API: the landing page optimizer, run from this install

Maxx tests the sections of a landing page against each other and sends more
visitors to what converts. Its sites and experiments live on Maxx itself
(Tracking202's control plane); these routes run them from this install, so
`p202 maxx` and the Tracking202 MCP's `maxx_*` tools can set up, publish
and read a test without the Maxx dashboard.

Every call is forwarded to Maxx's agent API (`/api/v1/mcp/lpo` on
my.tracking202.com, the same API the hosted Maxx MCP server proxies) with
the install's **Prosper202 customer API key**: the user's own, else the
account owner's. What the key may do is Maxx's decision, by its plan:

| Plan | Reads | Creates, edits, publishes |
| ---- | ----- | ------------------------- |
| Maxx Starter | yes | no |
| Maxx Pro, Scale, Agency | yes | yes |
| Prosper202 Pro (includes Maxx Starter) | yes | yes |

A key with no customer API key saved is a `409` with `details.reason`
`no_customer_key`: save it in Personal settings.

## Sites

| Method | Path | |
| ------ | ---- | - |
| `GET` | `/maxx/sites` | List the account's sites |
| `POST` | `/maxx/sites` | Create: `name`, `primary_domain`, `allowed_origins` (list of `https://…` origins) |
| `GET` | `/maxx/sites/{siteKey}/seen` | When the site's snippet last asked for a variant (`last_assign_at`) and when this install last sent it an event (`p202_last_event_at`) |
| `POST` | `/maxx/sites/{siteKey}/rotate-ingest` | Issue a new postback token; the old postback URL stops working |
| `POST` | `/maxx/sites/{siteKey}/revoke` | Revoke the site on Maxx (its status becomes `revoked`) |
| `POST` | `/maxx/sites/{siteKey}/connect` | Connect the site to this install: `install_url` (this install's `http(s)://` address) |

## Experiments

| Method | Path | |
| ------ | ---- | - |
| `GET` | `/maxx/experiments` | List |
| `POST` | `/maxx/experiments` | Create a draft: `site_key` and `name`, and any of `url_rules`, `sections`, `segments`, `goal`, `attribution_window_hours`, `algorithm` (a draft publishes once it has URL rules and sections) |
| `GET` | `/maxx/experiments/{key}` | The compiled experiment, with its `version` |
| `PATCH` | `/maxx/experiments/{key}` | Change any of those fields, `site_key` or `segments_warm_from` (`segments: null` ends segmentation); needs `expected_version` |
| `DELETE` | `/maxx/experiments/{key}` | Delete it (`204`) |
| `PUT` | `/maxx/experiments/{key}/sections` | Replace the sections and their variants; needs `expected_version` |
| `PUT` | `/maxx/experiments/{key}/goal` | Replace the goal; needs `expected_version` |
| `POST` | `/maxx/experiments/{key}/publish` | Start serving the draft; needs `expected_version` |
| `POST` | `/maxx/experiments/{key}/pause` | Pause (reads the current version when none is sent) |
| `POST` | `/maxx/experiments/{key}/archive` | Archive (reads the current version when none is sent) |
| `GET` | `/maxx/experiments/{key}/changes` | Who changed what: `since_id`, `limit` (1–500) |
| `GET` | `/maxx/experiments/{key}/stats` | Visitors and conversions by variant: `days` (1–180, default 30) |
| `GET` | `/maxx/experiments/{key}/sources` | Visitors, conversions and payout micros by variant for each Prosper202 traffic source account: `days` (1–180, default 30). A visit counts under the account its signed Prosper202 click names (a rotator link, or the landing page script's click for a visit straight to the page), `~none` when it came with none and `~other` past 24 accounts in a day; `skipped` lists days written under another set of sections |
| `GET` | `/maxx/experiments/{key}/test-plan` | How big one section's test has to be, from its stats (`days`, 1–180, default 180): `section` (required when the experiment has several) and the plan's figures, as `GET /reports/test-plan` takes them. Maxx shifts traffic toward winners, so the plan, which assumes an even split, is a guide (see [Split tests › Planning a test](../features/split-tests.md#planning-a-test)) |
| `GET` | `/maxx/experiments/{key}/insights` | Segments worth splitting the test by, each with the `warm_from` to send with them |
| `GET` | `/maxx/experiments/{key}/live` | Today's live counters, by variant |
| `POST` | `/maxx/experiments/{key}/edit-link` | A short-lived link to the visual editor, for a person to open |

`{siteKey}` and `{key}` are Maxx's own keys (`p202_…`, `exp_…`); a key of
another shape is a `404` before anything is sent.

Every route asks for the role permission `access_to_setup_section` and the
scope area `maxx` (`maxx:read`, `maxx:write`). AI connections made before
this release hold no `maxx` area until they are approved again.

## Versions and conflicts

Writes to an experiment send the `version` last read as
`expected_version`. When someone changed it since, Maxx answers
`VERSION_CONFLICT` and this install a `409` keeping `current_version`,
`expected_version` and `changes_since`: read it again and redo the change on
the current version.

## Previews and staging

Every write but the edit link previews with `?dry_run=1`: only reads are
sent to Maxx, and the answer says what would be sent (`change.method`,
`change.path`, `change.body`) and what the record holds now (`record`). The
same writes can be staged with `?staged=1` and applied later through the
change queue. The edit link changes nothing on the experiment, so it is
neither previewed nor staged.

## When Maxx refuses or cannot be asked

| Answer | Means |
| ------ | ----- |
| `422` naming a field | Maxx refused that field (`INVALID_SECTIONS`, `INVALID_GOAL`, …) |
| `409`, `details.reason` `key_refused` | Maxx refused the customer API key: save a current one |
| `409` naming Maxx's code | The plan does not include the step (`UPGRADE_REQUIRED`, `PERMISSION_DENIED`), or the record's state refuses it (`CAP_EXCEEDED`, `INVALID_TRANSITION`, `NOT_READY`, `NO_DRAFT`, `NO_EDITABLE_URL`) |
| `404` | No such site or experiment on this account |
| `429` | Maxx's rate limit: wait `Retry-After` |
| `503`, `details.upstream` `maxx` | Maxx could not be reached, or is down for maintenance: nothing was done; retry after `Retry-After` |
| `500`, code `write_committed` | A write was sent but its answer was lost or unusable (a timeout, a 5xx), so it may have been made: look it up before sending it again. A staged change that ends this way is closed as interrupted, not put back |
| `502`, `details.upstream` `maxx` | A read got an answer that cannot be used |
