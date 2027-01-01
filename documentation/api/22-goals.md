# Goals

A goal is a named outcome — an install, reaching level 3, the third
purchase, $20 spent in a week — and what reaching it is worth. Goals are
core (plan §2.2): web campaigns and both app platforms use the same ones.
Events are the evidence; a goal decides what they count as.

All endpoints live under `/api/v3/goals` and are governed by the `goals`
scope area (`goals:read`, `goals:write`, `goals:stage`). The CLI is
`p202 goal …` (see [the Go CLI](../cli/10-go-cli.md)); an AI app reaches them
through `p202 mcp` or the hosted connector as `goal_list`, `goal_get`,
`goal_create`, `goal_update` and `goal_outcomes` (loaded by `get_more_tools`).

| Method | Path | What |
|---|---|---|
| `GET` | `/goals` | List (filter `campaign_id`, `registration_id`, `scope=account`; `include_archived=1`) |
| `POST` | `/goals` | Create version 1 |
| `GET` | `/goals/{id}` | The current definition, the campaigns it is set on, its live outcome count |
| `PUT` | `/goals/{id}` | Edit: a new version when the definition changes |
| `DELETE` | `/goals/{id}` | Archive (`?dry_run=1` previews) |
| `GET` | `/goals/{id}/versions`, `/goals/{id}/versions/{v}` | Every version |
| `GET` | `/goals/{id}/outcomes` | Live outcomes (`subject_type`, `subject_id`) |
| `GET` | `/goals/{id}/campaigns` | The campaigns it is set on, paid or tracked |
| `PUT` / `DELETE` | `/goals/{id}/campaigns/{campaign_id}` | Count it on a campaign and pay for it there (`payable`, `payout`, `notify_traffic_source`) / stop |
| `PUT` / `DELETE` | `/goals/{id}/every-campaign` | Count an account goal on every campaign / stop (`?dry_run=1` previews) |
| `GET` / `POST` | `/goals/{id}/reevaluation` | Preview / apply re-evaluation under a version |
| `POST` | `/goals/validate` | Validate a definition (a read) |
| `POST` | `/goals/evaluate` | Evaluate definitions against events, writing nothing (a read) |

Writes are stageable (`?staged=1`); creates honor `Idempotency-Key`.

**Roles.** Goals are Setup's, as the two pages that edit them are: every
route, reads and the two computations included, needs a role with
`access_to_setup_section` (a `403` naming it otherwise), and a write to an
app's goal or the account's — create, edit, archive, re-evaluate — also
needs `manage_attribution_models`, as Setup › Mobile Apps' writes do. What a
campaign pays for a goal (`PUT`/`DELETE /goals/{id}/campaigns/…`) is the
campaign's, on Setup › Campaigns, and needs Setup alone. A role without
`access_to_campaign_data` reads the money as `null` with `"masked": true`:
a campaign's `payout` for a goal, a definition's `value.amount`, and an
outcome's (or a re-evaluation's) `value`. The routes asked for no role
before, so a Campaign viewer's key could create paid goals, set payouts,
re-evaluate past clicks (which announces new outcomes to traffic sources)
and read every payout.

Events reach goals from pixels and postbacks (`event=`), `POST /events` and
`p202.track()` on landing pages — see [web events](23-events.md) — and a
campaign's own goals are edited on its Setup › Campaigns page too. An app's
goals are edited on its Setup › Mobile Apps page with the same form, where
a window counts from the install and **After** makes a funnel step; a goal
that form cannot show whole (a second condition, a running sum, a window
from the other subject) is listed with its `p202 goal update` command
instead of being rewritten.

## Owners

Every goal has one owner (`scope`, `scope_id`):

- **`campaign`** — a campaign's own goal. It evaluates that campaign's clicks,
  and is payable there by default when its value is not `none`.
- **`registration`** — an app's default set. Campaigns attach the ones they
  count (`PUT /goals/{id}/campaigns/{campaign_id}`); an attached goal
  evaluates that campaign's clicks from the moment it is attached. The app's
  installs evaluate all of them once the Android intake exists (PR 5).
- **`account`** — goals every app of the account shares; what an
  account-wide SKAN encoding names.

Names are unique per owner. `after` may only name goals of the same owner.

## One goal on several campaigns

A goal is defined once and counted wherever it is set. Any goal of the
account, a campaign's own included, can be set on any of its campaigns with
`PUT /goals/{id}/campaigns/{campaign_id}`: from then on that campaign's
clicks reach it, and its `after` goals come with it. `payable: false`
counts it there without paying (the outcome and its conversion row are
written, `payable` 0); without it the campaign pays the goal's value, or its
`payout`. So a funnel whose goals belong to campaign 316 counts on 314 and
315 too:

```bash
p202 goal campaign set 12 314 --not-payable   # counted on ChatGPT Ads, not paid
p202 goal campaign set 12 315 --payout 4.00   # paid at 4.00 on 315
```

An account goal can count on **every** campaign instead
(`PUT /goals/{id}/every-campaign`, `p202 goal campaign set <id> all`): every
campaign's clicks, campaigns made later included, reach it from that moment
(`every_campaign_since`), tracked, and paid only where a campaign is set to
pay for it. `DELETE` turns it off; it then counts only where it is set.

A campaign that never chose goals (it has none of its own and pays for none)
keeps recording an `event=` postback as one plain, paid conversion, as before.
With a goal on every campaign, only the events that goal takes (its trigger
event with its `where` conditions holding, or a goal it waits for) are counted
by goals there: a `purchase` that goal takes becomes a tracked outcome, not a
paid conversion, until the campaign pays for the goal. An event it takes that
reaches no outcome yet (the third of three purchases, a goal it waits for, an
expired window) is still recorded as the plain conversion; if recording it
failed, the network's retry of the same event records it. A campaign that has goals of its own, or pays for one,
counts every event by its goals.

A share starts when it is made: events received before it are not
evaluated for that campaign (a re-evaluation does not reach back past it
either). Changing a share from paid to tracked or back keeps that start.
Removing one, or turning every-campaign off, stops the goal counting there
from then on and keeps what it already counted. The Setup › Campaigns page
lists the goals shared with a campaign, paid or tracked; sharing is done
through the API and the CLI.

## The definition

Strict: an unknown key anywhere is a `422` naming its path, and nothing is
cast (a count of `"3"` or `3.0` is refused).

```json
{
  "name": "Reached level 3",
  "trigger": {"event": "level_reached", "where": [{"prop": "level", "op": "gte", "value": 3}]},
  "threshold": {"count": 1},
  "after": [12],
  "within": {"days": 7, "from": "install"},
  "repeat": {"mode": "once"},
  "value": {"type": "fixed", "amount": "4.00"}
}
```

| Field | Form | Default |
|---|---|---|
| `name` | 1–100 characters | required |
| `trigger` | `{"event": "<name>", "where": [predicates]}` or `{"install": true}` | required |
| `threshold` | `{"count": 1–10000}` (the Nth matching event) or `{"sum": {"prop": "<prop>", "gte": <amount>}}` (a running sum) | `{"count": 1}` |
| `after` | up to 5 goal ids that must be reached first | `[]` |
| `within` | `{"days": 1–3650, "from": "install" \| "click"}` or `null` | `null` |
| `repeat` | `{"mode": "once"}` or `{"mode": "each"}` / `{"mode": "each", "max": 1–10000}`; with a `sum` threshold `each` requires `max` | once |
| `value` | `{"type": "fixed", "amount": …}`, `{"type": "from_property", "prop": "<prop>"}` (default prop `$revenue`), `{"type": "none"}` | none |

Predicates (at most 20, ANDed — a second goal expresses OR): `eq`, `neq`
(string, number or bool), `gt`, `gte`, `lt`, `lte` (numbers), `in` (a list of
1–50), `exists` (no value). A prop is a property name or `$revenue`, the
event's own revenue field. Event names are 1–64 of letters, digits and
`_ . : -`. Amounts are at most 999999.99999 with at most 5 decimal places.
An install trigger takes no `where`, a count of 1, `repeat: once`, no
`after`, no window, and no `from_property` value.

A sum that repeats must say how many times (`repeat.max`, refused by that
path without it): one $1,000 purchase against "every $0.01" would otherwise
reach 100,000 outcomes in one event. One event reaches at most `max` of a
goal, and the count is computed, not searched for. A summed value outside
±999999.99999 (the most one conversion holds) does not count, and the
running sum is held at `max × gte` (the largest threshold the goal can
still use), so progress reports at most that. A count goal may repeat
without a max: it grows by one per event. A definition stored before this
rule is shown with `definition_valid: false` and evaluates nothing until it
is edited.

The stored form is canonical — every key, defaults written out, amounts as
decimal strings — and a `PUT` whose canonical form equals the current one
is not a new version (`version_created: false`).

## Evaluation

The rules, and the cross-language vectors that pin them, are in
`tests/fixtures/app-sdk-contract/goals/README.md`; the server's evaluator
and the iOS SDK (which evaluates the goals an SKAN encoding names on the
device) are held to them; Android's goals are evaluated on the server, so
the Android SDK reports every event and evaluates none. In
short: events are evaluated in event-time order (`min(occurred_at,
received_at)`, then arrival, then event id), never arrival order; each event
under the goal version current when it was received; a window whose anchor
the subject lacks makes the outcome *ineligible* (`no_click`, `no_install`),
never re-based.

On the server, a subject's events are stored once (a retried event id is a
duplicate; the same id with different content is a `409`-class refusal; a
subject holds at most 10,000 events; an event's `revenue` is at most
±999999.99999) and evaluated in the same transaction.
`POST /goals/evaluate` answers at most 10,000 outcomes; one that reaches
more is refused with a `422` naming `events`.
An event that sorts before a stored one replays the subject: outcomes whose
reaching event moved are superseded (`replay`), outcome and conversion
alike, and nothing is withdrawn.

## What a reached goal pays

Every reached goal writes an outcome. When the subject has a click it also
writes a conversion through the ledger (`source: goal`, `source_ref:
goal:<id>:<version>`, `dedupe_key: goal:<id>:<version>:<n>:<event_id>`, the
event's `transaction_id` kept), so the click's value, its breakdown and MTA
see it like any other conversion. Whether it pays is the campaign's:

- a goal the campaign does not pay for (its own goal with no term, or a
  goal shared with it with `payable: false`) is tracked, not paid (the row
  carries the goal's value, `payable` 0);
- a campaign `payout` overrides the goal's value there;
- otherwise the goal's value: `fixed` pays; `none` is tracked; a
  `from_property` value pays only when the path the event arrived by may set
  a paid value (`revenue_trusted`) — an untrusted one is stored on the row
  but not credited (`value_note: untrusted_value`);
- a `fixed` value and a `payout` are in the account's currency, also on a
  campaign whose network pays in another one;
- an ineligible outcome never pays.

A payable goal whose campaign term has `notify_traffic_source` (the default)
tells the click's traffic source when it is reached, once, with
`[[p202_goal]]`, `[[p202_goal_id]]` and `[[p202_goal_value]]` filled; an
outcome written in place of an earlier one by a replay or a re-evaluation
is never announced again ([web events](23-events.md#telling-the-traffic-source)).

The click's value is the ledger's: `accumulate` campaigns add their payable
goal rows, `replace` campaigns show the latest. Attaching goals does not
change a campaign's payout mode; `GET /goals/{id}/campaigns` shows it.

## Installs

An Android install is a subject too ([24-android-installs.md](24-android-installs.md)).
It evaluates its registration's goals, the account's and — when it is
attributed and trusted — its click's campaign's; its outcomes carry
`app_registration_id`. Only an attributed, trusted install has a click, so
only its outcomes write conversions; the others count in the funnel.

- **The built-in install goal.** Every Android registration has one goal
  with `builtin: install` (created with the registration): triggered by the
  install, reached once, no value of its own. It cannot be edited, archived
  or re-evaluated. Its conversion *is* the install conversion — key
  `install`, source `app_install`, one per click — never a second `goal:`
  row. A campaign that lists no goals pays for installs at its default
  payout; one that lists goals pays only if it lists this one too, at the
  listed payout or its default.
- **Revenue from the app** pays a `from_property` goal only under the
  registration's `trust_client_revenue`.
- **Traffic-source postbacks.** A paid outcome of an install with
  `notify_traffic_source` on queues the click's traffic-source server
  postback, with `[[p202_goal]]` and `[[p202_goal_value]]`; the source hears
  about an outcome once (a pending postback of a replaced outcome is
  cancelled; a sent one is never repeated). Web clicks' postbacks join with
  the web events work.

## Re-evaluation

PurLink outcomes use `subject_type=purlink`. Each subject is one click's
landing page and offer, so events and retries from different offers remain
separate. The outcome's `purlink` object identifies its `click_id` and
`landing_page_id`. Use `subject_type=purlink` on outcome listing or
re-evaluation to select them. The existing defaults remain unchanged: to re-evaluate both
ordinary click events and PurLink events, run and paginate each subject type
separately. `next_after` is a subject ID within the selected type.

An edit leaves history alone. `GET /goals/{id}/reevaluation` previews, per
subject — a click with events on the campaigns the goal applies to, or with
`subject_type=install` (the default for a registration or account goal) an
Android install of the goal's registration, the account or those
campaigns — which outcomes
would be retired and written under a version (default the current one) and
what happens to each retired outcome's conversion — superseded by the new
row, or deleted where the new version no longer reaches the goal. `POST`
applies it, one click per transaction, and rebases the click onto the
version so later events and replays keep using it. The funnel count for a
click stays one, never two.

The goal is re-decided with its **dependents** — every goal whose `after`
names it, directly or through another dependent. If the new version stops
reaching a prerequisite, the goals reached behind it are retired too (their
conversions deleted or superseded); if it starts reaching it, the goals
that were waiting on it are written. `goals` in the answer (per click and
in total) lists them, and every retired or written row names its
`goal_id`. Their stored progress is replaced with the outcomes, so the next
event continues from the same answer a replay would give. Dependents never
add clicks — the selection and the 1,000-click cap are the goal's own — and
a dependent's version that cannot be evaluated (an invalid definition, a
missing prerequisite) is left exactly as it is.

A re-evaluation can return to an outcome an earlier one retired — the same
goal, version, repeat and event, for example a dependent whose prerequisite
stopped matching and then matched again. That outcome is revived rather than
written twice, and so is its conversion, whichever way it was retired: a
superseded conversion counts again, and one the re-evaluation deleted is
restored (with its revenue posted to the customer again when its deletion
voided it). A conversion someone deleted by hand stays deleted. The revived
conversion counts toward the click again under the campaign's payout mode
(on a `replace` campaign the latest conversion still sets the value, and a
revived one keeps its original place in that order).

## Examples

```bash
curl -X POST https://your-domain.com/api/v3/goals \
  -H "Authorization: Bearer YOUR_API_KEY" -H "Content-Type: application/json" \
  -d '{"scope":"campaign","scope_id":7,"definition":{"name":"Sale","trigger":{"event":"sale"},"value":{"type":"fixed","amount":"20.00"}}}'

p202 goal create --registration-id 3 --name "Level 3" --event level_reached --where "level gte 3" --value 4
p202 goal campaign set 12 7 --payout 5.00
p202 goal update 12 --count 2
p202 goal reevaluate 12          # preview
p202 goal reevaluate 12 --apply
```

## Website tracking plans

A website plan describes one campaign. Keep the JSON in version control. Use the exact names of existing goals to update them.
If a goal or a goal that depends on it is attached to another campaign, choose a new name before changing it. Preview and apply both check for shared goals.
Supply a `sample` with properties that satisfy the trigger, sum and payout rules. For a conversion valued from `order_total`, include a number such as `"sample":{"order_total":42.5}`. Use `sample_revenue` for top-level event revenue, for example `"sample_revenue":25` for a `$revenue >= 20` condition.
Browser actions are evaluated at receipt, just like the page beacon. If you supply both times, the earlier client time only measures delay. Without a receipt time the simulated action time is the receipt. Untimed browser actions advance the simulated clock. Review `timing_warning` for browser prerequisites. Two live actions may land in the same second and sort by random event IDs. Test equal timestamps with both ID orders. When order must be guaranteed, use server events with explicit ordered occurrence times. Consecutive saved server events form one batch. An ignored or rejected action separates batches. Without a receipt time, the batch uses the later of the next simulated time and the latest explicit event time. Omitted event times use that receipt time. Ties follow event ID order. A new `received_at` marks a later request. Each request commits separately. A late event may replace an earlier outcome during replay, but an unmatched prior outcome remains on the ledger. Test late adjustments separately from adjustments in the same batch. An untimed retry in a later request uses the stored occurrence time. Browser amounts allow up to five decimal places, and the encoded page request must fit in 16 KiB. Set `occurred_at` to Unix seconds to order events or omit it. A null time is invalid.
Hosted MCP accepts up to 5,000 JSON values per document. MCP responses are limited to 60,000 characters. Test visits can exceed the response limit even when the request fits. Plans cannot be paginated. Use `p202 goal plan preview --file plan.json --json` and the corresponding apply command for larger plans.
Keep browser and saved server event IDs distinct. Repeating an event ID with different content or changing its source between browser and authenticated API fails the entire test visit and prevents apply, even if you expect zero conversions. Keep JSON number types unchanged between preview and apply. Steps can appear in any order. Omitted goals are left alone. A renamed step creates another goal.

```json
{
  "version": 1, "campaign_id": 7,
  "steps": [
    {"name":"Tour","trigger":{"event":"tour"},"sample":{"room":"hall"}},
    {"name":"Inquiry","trigger":{"event":"saved"},"after":["Tour"],"conversion":true}
  ],
  "journeys": [
    {"visit_id":"rejected","expect":0,"events":[
      {"event_id":"a","name":"tour"},
      {"event_id":"b","name":"saved","source":"server","saved":false}
    ]},
    {"visit_id":"retry","expect":1,"events":[
      {"event_id":"a","name":"tour"},
      {"event_id":"b","name":"saved","source":"server","saved":true},
      {"event_id":"b","name":"saved","source":"server","saved":true}
    ]}
  ]
}
```

Send `{"plan":…}` to `POST /goals/plan/preview`. Review the step actions, previous terms, test visits and integration examples. Check `browser_delivery` before launch. The page script requires consent, campaign identity capture, a tracked landing page and a visitor ID linked to a recent click. Preview cannot confirm the live page or visitor. With capture off, browser actions are ignored even for previously linked visitors on an already open page and integration examples use the authenticated Events API. Model those actions with `source: "server"` and `saved: true` after a permitted server-side record is committed. A change in capture settings requires fresh approval before editing goals. The plan never turns capture on. To simulate authenticated server-only triggers, use saved server events in plan preview. The generic goal evaluator has no authenticated source setting. Review `legacy_event_routing` before the first goal. Even a tracking-only step switches the campaign's event-bearing pixels and postbacks to goal evaluation. Unmatched events stop recording plain conversions. Include steps for every event that must still pay. A server-only conversion requires the authenticated Events API.

Also review `unlisted_install_payout`. Its `before` and `after` flags tell you whether app installs without a payable goal of their own earn `campaign_default`. The first payable website goal can stop that payout. Removing the last payable goal can restore it. The approval includes this effect and the default amount. On a new visit, `expect` checks `conversions`, the number of payable goal outcomes including existing and shared goals outside the plan. Check `counted_conversions` and `click_payout` for the counted ledger rows and exact click value. Each outcome shows its payable `amount` and whether it was `counted`. A total outside the ledger range fails the visit and prevents approval. With `payout_mode` set to `replace`, only the latest payable row counts. With `accumulate`, all payable rows count. Changing payout mode requires a new preview. Approval covers their active definitions and payout terms too. Only named steps are edited or receive integration examples. Send the same object plus `approval` to `POST /goals/plan/apply`. An interrupted apply can be repeated. A changed plan or intervening edit needs a new preview. An unmet expectation prevents application. Both operations require Setup, campaign figures and `goals:read`. Applying also needs direct `goals:write`. Up to 50 steps commit together.

Use a normal goal definition with `after` expressed as names. Website visits have no install timestamp. Use `click` for `within.from` or omit the window. Steps track engagement by default. A conversion requires `trigger.server_only`, which the plan sets automatically. Only the authenticated events API satisfies it. If a goal has ever accepted browser events, use a new goal name to start paying it or replace a campaign payout override, including a zero override. Payment terms cover the whole goal, including older versions that may be reached during replay. The default is a fixed zero-value lead. Use `value` to specify a different value. Applying replaces any campaign payout override and turns traffic-source notifications off for the plan's conversion goals. Check `changes_terms` before approval.

Use `sample` for example event properties and `trigger.where` to test them. Each of up to 12 visits can include 100 events and 250 outcomes. The trace orders by event time, marks late arrivals and shows synthetic conversion IDs. No visits are persisted or sent. Model opt-out with `consent:false`, or set `admin:true` or `preview:true` on a visit or event. The integration must enforce those checks before either browser or server sends. On the server, post only after saving the record. Replace the example click ID with the genuine tracked ID and reuse a unique event ID on retries. Replace any example `revenue` with the amount from the saved server record. Keep API keys off the page. The `source` and `saved` fields belong only to test journeys.
