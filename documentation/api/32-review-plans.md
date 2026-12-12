# Review Plans API

A review plan says which reports to check, how often, and at what point a row
is worth acting on. Prosper202 runs each check on its schedule from the hourly
cron and records what it found; a check can also be run on request. The same
plans are on **Analyze › Review Plans**, in `p202 review-plan` and in the
connector's `review_plan_*` tools.

Every route needs the role permission `access_to_campaign_data`, because a
run carries cost and income. They sit under the `reports` scope area, which an AI
connection's key can read but not write: it can list and read plans and runs,
and saving, changing, running or deleting a plan takes another key.

## Endpoints

| Method | Path | Description |
| ------ | ---- | ----------- |
| `GET` | `/reports/review-plans/suggest` | A suggested plan for a few answers, with a body ready to save. Saves nothing |
| `GET` | `/reports/review-plans` | The account's plans, each with its checks |
| `POST` | `/reports/review-plans` | Save a plan (takes `Idempotency-Key`) |
| `GET` | `/reports/review-plans/{id}` | One plan |
| `PUT` | `/reports/review-plans/{id}` | Replace a plan: every field and the whole list of checks |
| `DELETE` | `/reports/review-plans/{id}` | Delete a plan, its checks and their runs (`?dry_run=1` previews) |
| `POST` | `/reports/review-plans/{id}/run` | Run the plan's checks now, or one (`{"check_id": 11}`) |
| `GET` | `/reports/review-plans/{id}/runs` | Recorded runs, newest first (`check_id`, `limit` 1 to 500, default 50) |

None of them is stageable, and only `DELETE` takes `dry_run`.

## A plan

```json
{
  "name": "Monday review",
  "target_mode": "cpa",
  "target": 40,
  "monthly_budget": 12000,
  "checks": [
    {"check": "wasted_spend", "cadence": "weekly"},
    {"check": "countries", "cadence": "monthly", "lookback_days": 60, "min_conversions": 5},
    {"check": "pacing", "cadence": "weekly", "pace_tolerance_pct": 10}
  ]
}
```

| Field | Rule |
| ----- | ---- |
| `name` | 1 to 100 characters |
| `target_mode` | `cpa` (the target is a cost per conversion) or `roas` (a return on ad spend as a multiple, 100 at most: `3` for 300%) |
| `target` | A JSON number above 0 |
| `monthly_budget` | A number above 0, or `null`. The `pacing` check needs one |
| `checks` | One or more, each check at most once, in the order the plan lists them |

Numbers are JSON numbers: `"40"` is refused, as is any key the plan does not
take. Each refusal names its field (`checks.2.cadence`).

### Checks

| `check` | What it does |
| ------- | ------------ |
| `wasted_spend`, `budget_moves`, `hours_of_day`, `countries`, `weekly_review` | Reads the account's report (keywords, campaigns, hours of the day, countries, traffic source accounts) over a window and flags each row past the plan's action points |
| `pacing` | Compares this month's spend with `monthly_budget` and flags a month heading over or under by more than `pace_tolerance_pct` (default 10) |
| `split_tests`, `breakeven_bids`, `late_sales`, `tracking_links`, `ad_fatigue`, `platform_claims`, `test_sizing`, `payback`, `cohort_retention` | Done on a page or command of its own: a run records that it is due and names where |

A check done on a page this version does not have is refused naming the
checks it does have. Every check in an answer carries `title`, `kind`
(`rows`, `pacing` or `page`), and `where`: the page, its path and the
`p202` command that does it.

`cadence` is `weekly` (each Monday), `monthly` (the first Monday of each
month), `quarterly` (the first Monday of January, April, July and October),
`half` (of March and September), `once` (due now, then never again) or
`launch` (only when run on request). A scheduled check runs at 06:00 on its day in
the account's time zone; `next_run_at` and `last_run_at` are unix seconds.

Fields only a `rows` check reads, each `null` for its default:

| Field | Default | Meaning |
| ----- | ------- | ------- |
| `lookback_days` | 14 weekly, 30 monthly or once, 90 quarterly, 180 half-yearly; 90 for `hours_of_day` | Whole days read, ending yesterday (1 to 400). An answer shows the default as `lookback_days_default` |
| `skip_recent_days` | 0 | Most recent days left out, for sales still to come (0 to 60) |
| `cut_multiple` | 1.5 | A row is cut past the target times this (above 1, at most 10): a CPA above 1.5 × target, or a ROAS below target ÷ 1.5 |
| `scale_multiple` | 0.8 | A row is scaled inside the target times this (between 0 and 1); only `budget_moves`, `countries` and `weekly_review` scale |
| `min_cost` | 1.5 × the target in `cpa` mode; in `roas` mode 1% of the monthly budget where one is set, else 0 | Spend a row needs before it is judged |
| `min_conversions` | 3 | Conversions a row needs before it is scaled |

A field the check does not read is refused rather than ignored. A number
with more decimals than its column keeps is refused naming it, never rounded:
`target` keeps 5, `monthly_budget`, `min_cost` and `pace_tolerance_pct` 2,
`cut_multiple` and `scale_multiple` 3. In `/suggest`, `target` takes 5 and
`budget` 2. A check sent
to `PUT` with its `id` keeps its runs and schedule; a check left out is
deleted with its runs; a check without an `id` is new. `POST` refuses ids.

## Suggesting a plan

`GET /reports/review-plans/suggest` ranks the checks for a few answers:
`type` (`ecom`, `saas`, `lead`, `app`, `agent`), `mode`, `target`, `budget`
(monthly), `aov`, `channels` and `other_channels`, `problems` (comma
separated: what worries you most), `currency` and `year`. `from_data=1`
reads the budget, sales (0 when it sold nothing) and order value you leave out from the account's
last 30 days of real (bot-filtered) traffic, and `filled_from_data` says
which it read. Without a budget and without data to read one from, it is a
`422` on `budget`.

The answer holds each suggested check with why and how often, the checks it
left out and why, the year as a calendar of first Mondays, and `draft`: a
body `POST /reports/review-plans` saves as it stands. `draft` is `null`
without a `target`, since a plan cannot have action points without one.

```bash
curl -s -H "Authorization: Bearer $KEY" \
  "$URL/api/v3/reports/review-plans/suggest?target=40&from_data=1&problems=waste,pacing" \
  | jq '.data.draft' \
  | curl -s -X POST -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" \
      -d @- "$URL/api/v3/reports/review-plans"
```

## Runs

A run records `status`, `flagged_rows`, the window it read (`window_from`,
`window_to`, unix seconds) and `result`:

| `status` | Meaning |
| -------- | ------- |
| `flagged` | Rows to cut or scale (`result.rows`, each with `action`: `cut`, `scale` or `watch`) or a month off pace |
| `clear` | The check ran and found nothing to act on; `result.rows` may still list rows to `watch` |
| `due` | A page check's time has come: `result` names the page and command |
| `failed` | The check could not run; `result.reason` says so, and the server's error log has the detail. A scheduled run is tried again an hour later |
| `unavailable` | Prosper202 does not do this check |

A rows result carries the action points it used (`cut_at`, `scale_at`,
`min_cost`, `min_conversions`), `rows_read`, `rows_judged` (rows that spent
`min_cost`), `rows_kept`, the counts `cut`, `scale` and `watch`, and
`complete` false when the report had more rows than it read.

Being past an action point is not enough to act on. A row on target that
spent C at a target cost per conversion T expects C ÷ T conversions, and its
count is Poisson: a $60 row at a $40 target has none 22% of the time. Each
row past a point carries `chance_if_on_target`, how often a row exactly on
target would look as far off (at most so many conversions for a cut, at
least so many for a scale), and the rows are cut or scaled only where
Benjamini-Hochberg across the rows judged keeps the share of calls that are
chance under `false_call_rate` (0.1). A row past the cut point that is not
yet called is listed with `action: watch`; one past the scale point that is
not is left out. In `roas` mode income is counted in the check's average
order value at twice the spread of a count, so one large order is not read
as many sales; with no sale in the check to take an order value from, a row
past the cut point is only watched and `chance_if_on_target` is `null`.

Sales still to come are counted. `share_arrived` is the spend-weighted share
of the window's eventual sales that the account's delay curve
(`GET /reports/late-sales`, `curve_share_arrived`) says are in by now; days
older than the curve's 60 days and windows ending more than 30 days ago
count as whole (1). A row's `conversions_expected` is its conversions
divided by it, and `cpa` and `roas` are judged on what is expected, so a
window ending yesterday is not read as worse than it will be. Each row
lists `conversions` as seen. A stored result that can
no longer be read is answered with `result: null` and
`result_unreadable: true`, never as an empty result.

Running on request leaves the schedule as it was, except that a `once` check
that has run has no next run. A `404` names the plan, or the check when
`check_id` is not one of the plan's.

## Deleting

`DELETE /reports/review-plans/{id}?dry_run=1` answers what would go and
deletes nothing:

```json
{"data": {"dry_run": true, "action": "delete", "resource": "reports/review-plans", "mode": "hard",
  "record": {"id": 3, "name": "Monday review", "...": "..."},
  "cascade": [{"resource": "review-plan-checks", "count": 4}, {"resource": "review-plan-runs", "count": 12}]}}
```

Without it the plan, its checks and their runs are deleted (`204`).
