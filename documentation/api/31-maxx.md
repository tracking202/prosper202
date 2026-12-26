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

A site's snippet keeps a visitor id in the visitor's browser:
[what to put in your privacy policy](../features/privacy-policy.md#maxx-the-landing-page-optimizer).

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
| `GET` | `/maxx/experiments/{key}/results` | Which variant is winning, per section: `days` (1–180, default 180), `confidence`, `mde` ([below](#results)) |
| `GET` | `/maxx/experiments/{key}/insights` | Segments worth splitting the test by, each with the `warm_from` to send with them |
| `GET` | `/maxx/experiments/{key}/live` | Today's live counters, by variant |
| `POST` | `/maxx/experiments/{key}/edit-link` | A short-lived link to the visual editor, for a person to open |

`{siteKey}` and `{key}` are Maxx's own keys (`p202_…`, `exp_…`); a key of
another shape is a `404` before anything is sent.

Every route asks for the role permission `access_to_setup_section` and the
scope area `maxx` (`maxx:read`, `maxx:write`). AI connections made before
this release hold no `maxx` area until they are approved again.

Tracking202's hosted MCP server runs its own Maxx tools. Before a connection
uses them it asks the install to confirm its Prosper202 customer API key
(`POST /connect/licence-proof`), which an install answers from 1.9.81. The key
itself stays on the install. It answers only for the address the connection
was approved at. A connection approved before 1.9.81 is answered for the
install owner's tracking domain; if the app was connected at another address,
connect it again.

## Results

`results` reads the experiment and its daily stats and answers each section
as a split test, from that section's control (the variant marked `control`,
else the first): the chance each variant converts best, its expected loss,
its lift over the control with an interval, the verdict and the days left.
The fields are the landing page split test's
([split tests](../features/split-tests.md#reading-the-results)), the hold on
a call included, with `settings.adaptive` true and these differences,
because Maxx moves traffic toward the variants that are winning:

- No `sample_ratio`, `expected_visitors`, `split_share`, `z`, `p_value` or
  `p_value_holm`: an uneven split is what Maxx does, not a fault, and a
  z-test on a split Maxx steered is not one.
- The days left come from the slowest variant still in the running (the
  control, and any variant with at least a 1% chance of being best or in
  the top two), at its own visitors a day: its average over the last 7
  whole UTC days counted, a day without its rows counting as a day without
  visitors. A variant still short of visitors that had none in those days
  leaves the days left null.
- A comparison requires Maxx to confirm that the rows are final and from
  the current setup. `days_left_out` counts days with rows only from an
  earlier setup. Older answers use the date and version of the last
  change when available (`counted_after`) to produce descriptive counts.
- A section with unconfirmed measurements returns `analysis: null` and
  `warnings` includes `comparison_unconfirmed`. When Maxx cannot name when
  the setup changed, `warnings` also includes `edits_unknown`.

When Maxx reports that older traffic can still convert under the previous
attribution window, `warnings` includes `conversions_from_before_change`.
Recent rows waiting for more conversions are excluded and produce
`days_still_collecting`. A section whose variants cannot be compared (one
variant, more than 10, one with no visitors since the change, or one with
more conversions than visitors) answers
`analysis: null` and says why in `problems`; rows for a variant the
experiment no longer has are left out (`variants_not_in_config`). An
experiment with no published sections is a `409`. A role without access to
campaign data gets no counts, and nothing read from them until the variants
have 30 conversions each between them, as with the landing page split test.
Revenue per visitor and segments are not compared.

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

### Count paid orders for one campaign

Choose a campaign in the connected installation and confirm that the signed bridge reports paid orders. In Maxx, set the goal to **Prosper202 conversion** and enter the campaign ID in **Paid orders only**. In the CLI, use the version read from the experiment.

```sh
p202 maxx experiment set-goal "$EXPERIMENT" --expected-version "$VERSION" \
  --goal '{"type":"p202_conversion","params":{"purchase_campaign_id":7},"reward":"fixed"}'
```

Pass that goal object to `maxx_experiment_set_goal` over MCP, then read the saved goal back before publishing. Confirm that the campaign filter survived. Older Maxx services may omit it. Keep the experiment paused until both the filter and the signed bridge are available.

The signed `conversion.recorded` payload carries `paid_order`. A qualifying order requires a payable provider sale or a goal reached by `purchase` or `order_paid`, a transaction ID and an explicit positive amount. A purchase goal also requires positive revenue on an authenticated `POST /events` submitted by your server. Pixel and legacy events remain eligible for normal payouts but never confirm payment for this filter. A fixed commission alone, a campaign default, an amount without a required exchange rate, a lead, a cart or a refund cannot qualify. Emit the purchase event only after the server confirms payment. A pixel alone cannot verify the order. General conversion experiments omit the campaign filter and retain their existing behavior.

If a generic postback arrives first, a verified provider notification for that same live order can confirm payment. The paired Maxx receiver must advertise `paid_confirmation_v1` in its signed configuration. The original delivery and sale stay unchanged. A single `conversion.paid_confirmed` delivery reuses the order key, has a distinct delivery ID and can credit only a matching purchase experiment. It is never sent to other subscribers. A reversal, changed payment, disconnected site or consent refusal before dispatch cancels it. While the paired webhook is stopped, because its deliveries kept failing or its address answered 410, the confirmation is held with the webhook's other events ([A dead webhook](20-ltv.md#a-dead-webhook)), and a sale recorded meanwhile can still be confirmed. Reviving the webhook sends its held events oldest first, so the sale before its confirmation, unless the sale's own delivery fails again and waits for a retry. Revived for new events only, it is sent neither, but a payment notice that arrives after that revival still sends its confirmation, without the sale. A webhook that was deleted or disconnected holds nothing. A confirmation is sent only while its sale is at most 7 days old. One neither sent nor cancelled by then ends as `failed`, and its last response says why:

| Last response | When |
|---|---|
| begins `held:` | The webhook was not revived with its held events within 7 days of the confirmation being queued |
| begins `expired:` | It was still waiting to be sent 7 days after it was queued |
| begins `paid confirmation suppressed:` | It came up to be sent when its sale was already more than 7 days old |
| The receiver's own answer | Its attempts ran out or it was answered `410`, and the webhook was not revived with its held events in time |

For a provider-first order with a capable paired receiver, the sale, receipt and Maxx delivery commit together. A retry of that order reuses the existing sale and delivery. After a reversal Maxx receives the original conversion event with `paid_order` set to false. Other webhook subscribers receive the original event.

When Shopify confirms a refund and Prosper202 is still waiting to record its reversal, the paired Maxx delivery waits for settlement. A Shopify order reported as fully refunded keeps its gross sale in the ledger and is ineligible for paid-order credit, including on later retries.

The reversal itself then reaches the paired webhook as a `conversion.recorded` with a negative `payout` and `paid_order` set to false. See [Maxx direct attribution](../features/maxx-direct-attribution.md) for its fields and for what is not sent.

Early installations already stamped 1.9.81 need the payment receipt schema as well. Check `database_upgrade_needed` in system info or open `202-config/upgrade.php` while signed in. Verified provider notifications return a retryable 503 until the missing schema is repaired. Resend them after the upgrade.

Prosper202 binds each verified receipt to one sale per account and payment provider, whether the provider or a generic postback arrives first. A receipt already linked to one click cannot confirm a sale on another click. If queueing a confirmation fails, the provider can retry the same sale. A successful retry queues one confirmation. Different payment providers can issue the same receipt number for distinct sales.

A verified refund that arrives before the provider's sale notification can bind the matching postback to that provider. Repeating the refund still reverses only that postback. An unrelated goal with the same transaction ID keeps its payout. Another provider must record its own sale before it can reverse that sale.

Paid-order credit requires a notification that verified for exactly one account. When multiple accounts share verification credentials, their normal conversion payouts still follow the existing ledger rules. A held notification retains the verification evidence from its arrival. Older held records without that evidence can still be recorded in the ledger.
