# AI agent limits

Spend caps, step limits, approval rules, a kill switch, a spend-spike check
and a log of every decision, held to the writes an AI agent makes with a key.
The page is Account › AI agent limits; the CLI is `p202 agent-guard`; the
connector's tools are `agent_guard_show` and `agent_guard_check` (listed by
`get_more_tools`). Each check writes a decision to the log. With `will_run`,
an allowed change counts toward the limits. Read-only and staged MCP
sessions offer `agent_guard_show` for inspecting the current limits and omit
the check tool. The CLI also refuses `p202 --staged agent-guard check`
because it cannot defer the log entry. Use `p202 agent-guard show` to
inspect the limits.

| Method | Path | Auth | Description |
| ------ | ---- | ---- | ----------- |
| `GET` | `/agent-guard` | Bearer | The limits, the policy and how the account stands against them |
| `PUT` | `/agent-guard` | Bearer | Save the limits whole |
| `POST` | `/agent-guard/kill` | Bearer | Turn the kill switch on, and pause what agents changed |
| `POST` | `/agent-guard/reset` | Bearer | Reset the kill switch; nothing is turned back on |
| `GET` | `/agent-guard/log` | Bearer | The decisions, newest first (`limit` 1-500, `before`) |
| `POST` | `/agent-guard/check` | Bearer | Ask the limits before a change made outside Prosper202 |

## Before you save your own

An account that never saved limits is held to the starting ones: they are on,
enforcing, and hold AI assistant connections. Every raise of a budget or a
bid asks a person, and so does turning on anything that spends. Pausing,
lowering, setup changes and deletes run and are logged (deletes wait only when
you say so). There are no caps and no kill switch line until you set them, but
the kill switch itself works. `GET` answers `saved: false` until the first
save.

## Who is held

A request signed in through the app is a person and is never held. A key is
held while the limits are on (`enabled`) and cover it: `applies_to:
ai_connections` covers the keys made by connecting an AI assistant (the
default), `api_keys` covers every key. A key whose kind cannot be read counts
as an AI connection's. While the kill switch is on, a key the limits cover is
held even when they are off.

Reading the limits needs a key that may read (`agent-guard:read`, which an AI
connection's read scopes include). Saving them and the kill switch need the
role permission `access_to_personal_settings`, as making a key does, and a key
the limits hold is refused (403 `forbidden`) whatever its scope: a person
changes them, signed in or with a key they do not hold. `POST
/agent-guard/check` uses the read scope, so a held agent may ask even
though the check records a decision.

## What a held key's write meets

Every write a held key sends through the v3 API is one of the policy's tools:
`ad_campaign_pause`, `ad_group_pause`, `ad_pause`, `ad_campaign_activate`,
`ad_group_activate`, `ad_activate`, `ad_group_set_target`,
`ad_tracking_template`, `ad_event_settings`, `delete`, or `setup_change` for
any other change. A tool for one area (`campaigns.write`, `rotators.delete`)
takes the general one's place when the policy lists it. `POST
/campaigns/setup` is checked and logged once for each kind of record it would
create, and refused when any of them is.

`ad_group_set_target` is a change to a ChatGPT Ads ad group's Target CPA, a
`bid` checked against the target the ad group has now at OpenAI.

Creating a ChatGPT Ads ad group that starts active is judged as
`ad_group_activate`, with the campaign as its `object_id`. Creating a paused
one is a `setup_change`. A new ad group with its own `target`, active or
paused, is also judged as `ad_group_set_target`: from the target of the ad
group it copies to the new one. The stricter of the two answers holds, and
the log keeps the bid `from` and `to`. A new ad group that copies its bid is
not a bid change.

Every ad group a held key creates counts as one change, made to that ad group
when it was created. Within the cooldown, raising it, turning it on or copying
it to a higher target asks. The log's `note` names it and the one it copies.
When OpenAI's answer to a create is lost, the new ad group's id is not known,
so for the cooldown (at least 24 hours) raising or turning on any ad group
other than the one it copies, or making a live copy of one, asks.

An ad group a held key created that is not live is judged by its bid when it
goes live. Turning it on, or creating a live copy of it, is also judged as
`ad_group_set_target`, from the bid that the ad group the copies started from
has now. So a copy put aside does not keep a bid that a person has lowered
since. An ad group no held key created is turned on with the bid it has. So
is one created more than 90 days ago, since the log no longer names it.

A write that removes something without being sent as `DELETE` is checked as a
`delete`: deleting or resetting subids, undoing an upload, merging LTV
customers or companies, revoking a Maxx site, archiving an experiment,
scheduling a deletion (`POST /system/retention/delete-before`), changing
automatic deletion (`PUT /system/retention`) or how long the audit log keeps
its lines (`PUT /audit/settings`), replacing a redirector's rules
(`PUT /rotators/{id}/rules`, whatever the new set keeps), and a sync job or
re-sync that prunes. A method's case does not matter: `delete` is `DELETE`.
Only the v3 API is held; the v1, v2 and legacy APIs, which an AI
connection's key cannot use, are not.

- **Dry run** (`mode: dry_run`): every write is
  refused with `guard_dry_run` and logged with what the limits would decide.
- **Enforce** (`mode: enforce`, where an account starts): a write the limits allow runs. One they would ask about is
  refused with `guard_ask`; sent again with `staged=1` it waits in Staged
  changes for a person to apply. One they refuse is `guard_denied`, staged or
  not.
- **A delete waits for a person before the limits are asked**, in either mode
  and with the limits off: an AI connection's delete, merge or undo is refused
  with `person_approval_required` unless it is sent with `staged=1`, and it
  cannot apply one ([staged writes](00-api-integrations.md#staged-writes)). A
  removal refused that way is not in the log. The kill switch still refuses
  the proposal too.
- A staged change a held key applies is checked again, against what is there
  then; one a person applies is that person's approval. An ad group is
  created with the bid saved in the proposal, so when the same request would
  now copy another bid, it is judged as a bid change from the one the copied
  ad group has now. When that bid cannot be read, or differs in more than its
  Target CPA (the strategy, an audience multiplier), it asks.
- A decision that rests on something the account cannot read (spend or
  conversions in another currency, a campaign's budget the platform did not
  answer, a campaign being turned on that is in neither budget list, a create
  tool with no `value_arg` under a cap, a campaign id longer than the log's 128
  characters while a cooldown is set) asks instead of allowing. Conversions
  in another currency are not counted toward the cost per conversion. An ad
  group or ad being turned on spends within its campaign's budget, so it adds
  nothing to the caps.
- Limits whose stored policy does not read refuse every key's writes, held or
  not, since who they hold is not known. A person signed in starts over on
  Account › AI agent limits, which saves a dry run holding every API key and
  keeps the kill switch as it is; the kill switch
  can be turned on there too. Before the 1.9.80 upgrade has run there are no
  limits to read; after it, a missing table refuses as well.
- A held key's writes to one account are checked and run one at a time: the
  decision, its log entry and the write happen before the next is checked. A
  write that waits more than 15 seconds for another is refused with 409
  `conflict` (`details.reason` `agent_limits_busy`), not checked and not run; send it again.

Each refusal carries `details.decision`, `tool`, `kind`, `mode`, `reasons`
(each a `code` and a `text`) and `log_id`.

## The policy

```json
{
  "enabled": true,
  "applies_to": "ai_connections",
  "policy": {
    "mode": "enforce",
    "currency": "USD",
    "default_action": "ask",
    "caps": { "daily_spend": 500, "monthly_spend": 12000, "campaign_daily_budget": 150 },
    "steps": { "max_budget_change_pct": 20, "max_bid_change_pct": 15, "max_budget_cut_pct": 0, "max_changes_per_24h": 12, "cooldown_hours": 24 },
    "approval": { "any_increase": true, "budget_increase_over": 100, "new_spend": true },
    "kill_switch": { "target_cpa": 40, "cpa_multiple": 1, "hours": 6, "min_spend": 50, "roas_floor": 0, "pause_hours": 72 },
    "anomaly": { "spend_multiple": 3, "baseline_hours": 24 },
    "tools": {
      "ad_campaign_pause": { "kind": "pause", "action": "check", "campaign_arg": "object_id" },
      "ad_campaign_activate": { "kind": "enable", "action": "check", "campaign_arg": "object_id" },
      "delete": { "kind": "delete", "action": "ask" },
      "google_ads.set_budget": { "kind": "budget", "action": "check", "campaign_arg": "campaign_id", "value_arg": "amount_micros", "scale": 1000000 }
    }
  }
}
```

- `caps`: today's spend against the daily budgets, the month's spend as the
  budgets would end it, and one campaign's daily budget, in `currency`. 0
  turns a cap off. Days and months are the account's own, from midnight in
  its time zone. Spend counts every platform in the spend ledger. The budgets
  the caps add up are what the call gives (or, for a held write turning a
  ChatGPT Ads campaign on, what OpenAI answers), with each budget change,
  campaign turned on and campaign made that was logged as run in the last 24
  hours laid over them: a raise counts at the larger of the logged and given
  amounts. So a change the platform's answer does not show yet still counts,
  and two changes checked on one stale read cannot go over a cap together.
  When the spend ledger shows another platform spending in the last 7 days, a
  held write that turns spend on asks, since that platform's budgets cannot be
  read.
- `steps`: how far one change may move a budget or bid (a larger step asks a
  person first), how many changes a day (at most 5000), and the hours between
  two changes to one campaign (a raise sooner asks a person first).
  `max_budget_cut_pct` is how far a campaign's budget may fall in 24 hours
  before a cut asks a person first, measured from the most the campaign had in
  that time, so many small cuts add up to one; it is under 100, and 0, where it starts,
  puts no limit on cuts. Pausing is never held to it.
- `approval`: with `any_increase` (on unless it is `false`) every raise of a
  budget or a bid asks a person first, whatever its size; without it, a raise
  over `max_budget_change_pct`, `max_bid_change_pct` or `budget_increase_over`
  does. With `new_spend`, turning anything on asks a person first.
- `kill_switch`: reads `hours` hours of clicks, each with its spend and the
  sales its clicks brought (by the hour of the click, not of the sale). The
  newest hours, too young for half their sales to be in, are left out, and
  each hour read counts only the share of its sales the account's measured
  delay from click to sale says is in by now. At a cost per sale of
  `target_cpa` × `cpa_multiple` those hours would bring a number of sales;
  the switch trips (in enforce mode) when the sales that came are so few that
  a Poisson count at that number gives them by chance less than once in 2,400
  checks, and only once that number is 5 or more and `min_spend` is spent.
  The window is checked again every hour and a trip stays on, so the 1% is
  spread over a day: a campaign at the target trips on fewer than 1 day in
  100, and one at twice the target is stopped the same day once its six hours
  would bring about 30 sales at the target (measured by simulation; at a few
  sales an hour, set more `hours`). `roas_floor` is the same test on sales
  value: a return on spend under it trips only when that little value would
  come by chance as rarely, allowing for how much one sale's value varies.
  It needs positive spend in the window: a refund with no spend cannot trip
  it.
  While it is on, a key the limits cover may only pause, until a person
  resets it, and what agents changed in the `pause_hours` hours before is
  paused (below). The
  delay is measured on sales of clicks 30 to 120 days old; until 20 of them
  are there neither rule is judged. A rule whose figures are not known is not
  applied: with conversions in another currency (or none recorded) in those
  hours the cost per conversion is not known, with sales in another currency
  the return on spend is not, and with fewer than 20 sales in the last 90
  days in `currency` how much a sale's value varies is not; none of them
  trips the switch, and a write that rests on the rule asks instead.
- `anomaly`: when the last full hour's spend is over `spend_multiple` times
  the median hour of the `baseline_hours` before it (the hour under way is
  not compared), a change that adds spend asks
  a person first.
- `tools`: `action` is `allow`, `check` (held to the caps and steps), `ask` or
  `deny`; deny wins over ask. A tool the policy does not list gets
  `default_action`. Under `allow`, two of them are still checked by the rule
  an account starts with: `ad_group_set_target`, and `ad_group_activate` for
  an ad group created active. So limits saved before these writes existed
  hold them too.

`PUT` saves the three fields whole; unknown keys are refused, never dropped.
A limit the policy leaves out is saved at its starting value (the values a
`GET` answers before the first save), never as 0, which turns a limit off.
`GET` on an account that never saved them answers `saved: false` with the
starting policy, which is in force. Limits saved before 1.9.80 have no
`any_increase`, `max_budget_cut_pct` or `pause_hours`; they read as `true`, 0
and 72.

## What the kill switch pauses

Turning the kill switch on, by hand or because it tripped, pauses what agents
changed in the last `pause_hours` hours (72 to start with, at most 2160; 0
pauses nothing). It never deletes anything, and resetting it turns nothing
back on: you decide what runs again.

Agents are the keys the limits cover (`applies_to`), whether the limits are
on or off. Under `ai_connections` an ordinary API key, such as a script's or
the one `p202` and `p202 mcp` use, is not stopped and what it changes is not
listed, apart from what it asked the limits about first (`POST
/agent-guard/check`); choose `api_keys` to cover it.

What was changed is read from the log below:

- ChatGPT ads (campaigns, ad groups, ads), Maxx experiments and offer tests
  that such a key changed are paused by Prosper202. One the agent deleted last
  is left out, since there is nothing to pause; so is a write that changed
  nothing (turning on an ad that was on).
- Whatever an agent said it changed on another ad platform (`POST
  /agent-guard/check` with `will_run`), or asked about and was told to ask a
  person, is listed for you to pause there: Prosper202 has no connection that
  could. Only calls the policy lists as reading, pausing or deleting are left
  out. A tool whose campaign cannot be told from its arguments is listed by
  them, with the level `call`. Google Ads location bids, the one change
  Prosper202 makes there, are listed by their destination
  (`location-bids`).
- A change you applied from Staged changes counts as the agent's, since the
  agent proposed it. One still being applied when the switch goes on is not
  made (409 `conflict`, `details.reason` `kill_switch_on`) and stays staged:
  apply it again if you still want it.
- What you turn on in Prosper202 while the switch is on, yourself or by
  applying an agent's proposal, is your decision and keeps running, also when
  it was still waiting to be paused. While Prosper202 is pausing something,
  turning on waits for it, and answers 409 `conflict` after 15 seconds
  (`details.reason` `agent_limits_busy`): nothing was sent, so send it again.
- Campaigns, trackers, rotators, links and landing pages in Prosper202 itself
  spend nothing and have no paused state, so they are left as they are.

Turned on by a person, the switch pauses all of that again, also what you
turned back on after an earlier time. Turning it on while it is on lists
nothing new: reset it first. Turned on by the figures, it leaves what
an earlier list held as you left it, unless an agent has changed it since.

A platform that does not answer is tried again by the cron job, at growing
intervals of up to an hour and 30 times in all. `GET /agent-guard` says how it
stands in `pauses`:

```json
{
  "killed_at": "2026-12-25T09:30:00+00:00",
  "listed": true,
  "counts": { "pending": 0, "paused": 2, "not_paused": 0, "by_hand": 1, "cancelled": 0 },
  "items": [
    { "platform": "google_ads", "connection_id": null, "level": "campaign", "object_id": "123",
      "agent": "Claude", "tool": "google_ads.set_budget", "changed_at": "2026-12-25T08:12:00+00:00",
      "status": "by_hand", "detail": null, "updated_at": "2026-12-25T09:30:01+00:00" }
  ],
  "has_more": false
}
```

`listed` is false for the moment before the cron job has made the list.
`pending` is still to be paused, `not_paused` was refused by the platform with
its reason in `detail`, `by_hand` is yours to pause, and `cancelled` is left
running: the switch was reset before its turn came, or you turned it on
yourself with the switch on, paused by then or not. `changed_at` is when the
agent last changed it. The items that need you come first, 200 at most. After a
reset `pauses` keeps the last list; it is null when there never was one, or
while a switch turned on before 1.9.80 is still on.

## Checking a change made elsewhere

Prosper202 makes no call to an ad platform's budget or bid tools. An agent
that is about to call one asks first:

```http
POST /api/v3/agent-guard/check
{"tool": "google_ads.set_budget", "args": {"campaign_id": "123", "amount_micros": 65000000}, "budgets": {"123": 50}, "will_run": true}
```

```json
{"data": {"decision": "ask", "may_run": false, "logged_as_run": false, "mode": "enforce",
  "reasons": [{"code": "step_too_big", "text": "Raises the budget by 30%; the most per step is 20% (up to 60)."}],
  "campaign": "123", "from": 50, "to": 65, "change_pct": 30, "log_id": 812, "enabled": true}}
```

Pass the amounts read from the platform (`budgets`, `bids`, `paused_budgets`,
by campaign id) so the caps and steps are checked against them. Under a daily,
monthly or per-campaign cap, `budgets` lists every running campaign's daily
budget and `paused_budgets` the paused ones', since the caps add them all up;
a call that raises or turns on spend without them asks, since what they add up
to is not known. A logged check keeps the tool's arguments with any whose name
says it holds a credential (a token, secret, password or key) replaced by
`[redacted]`. `may_run` is true when the limits are off and the kill switch is
too, or when they allow the call in enforce mode. With `will_run`, an allowed
call is logged as run and counts toward the change limit and the cooldown, and
its new budget is laid over the budgets the next check is given. Every check
to one account is made one at a time, so two cannot both be let through on the
same count or the same cap (409 `conflict` after 15 seconds' wait).

The check also answers for Prosper202's own writes, by the tool's name and the
arguments the log shows for it. It does not read OpenAI, so give the current
targets in `bids` by ad group id; without them a bid change asks. For a bid
change, send `object_id` (the ad group) and `target_micros`. For an ad group
created active, send `ad_group_activate` with `level` `campaigns` and
`object_id` (the campaign), and for one with its own target also
`like_ad_group` and `target_micros`. `bid_from` names the ad group a bid is
judged from when that is another one; its target is then the one to give in
`bids`.

```http
POST /api/v3/agent-guard/check
{"tool": "ad_group_set_target", "args": {"object_id": "adgrp_12", "target_micros": 33000000}, "bids": {"adgrp_12": 30}}
```

## The log

`GET /agent-guard/log` lists each write a held key sent and each check, with
the decision, its reasons, whether it ran, the arguments and the policy
version, keeping only the fields the policy's `audit` lists (all of them when
it is empty). While the limits are off, a covered key's write is listed only
when the kill switch could pause what it changed. `note` says when a write did
not run, changed nothing, or is `not confirmed`: the platform's answer was
lost, so it counts as a change and may have been made. For a write that
created an ad group it names that ad group and the one it copies. The fields the limits
count changes by (the time, tool, kind, campaign, the amounts from and to, the
decision and whether it ran) are kept whatever `audit` lists, and shown only
when it lists them. Entries are kept 90 days. `meta.before` names the id to
pass as `before` for the next page.
