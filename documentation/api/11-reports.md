# Reports API

Aggregate performance data across campaigns, networks, time periods, and dimensions.

## Endpoints

| Method | Path | Description |
| ------ | ---- | ----------- |
| `GET` | `/reports/summary` | Overall performance summary |
| `GET` | `/reports/breakdown` | Performance by dimension |
| `GET` | `/reports/timeseries` | Performance over time |
| `GET` | `/reports/daypart` | Performance by hour of day |
| `GET` | `/reports/weekpart` | Performance by day of week |
| `GET` | `/reports/groups` | Traffic grouped by up to four dimensions, nested, every group with its totals (see [Group Overview](#group-overview)) |
| `GET` | `/reports/payout` | One campaign's default payout, which the break-even rankings price a click with (see [A campaign's payout](#a-campaigns-payout)) |
| `GET` | `/reports/pacing` | Where this month's spend lands at today's pace, and the average daily budget that lands it on a budget or a target cost per sale (see [Monthly spend pacing](#monthly-spend-pacing)) |
| `GET` | `/reports/late-sales` | The recent days' sales still to come, by traffic source, and cost per sale and ROI as expected once they arrive (see [Sales still to come](#sales-still-to-come)) |
| `GET` | `/reports/bot-clicks` | Every click scored for bot likelihood, with what the likely ones cost, the addresses and placements to exclude, and a review request for the ad platform (see [Bot clicks](#bot-clicks)) |
| `GET` | `/reports/review-plans` | Saved review plans: which reports to check, how often, and their action points (see [Review Plans](32-review-plans.md)) |
| `GET` | `/rotators/{id}/stats` | One rotator: its totals, each rule, and its default (see [Rotator stats](#rotator-stats)) |

## Common Query Parameters

All report endpoints accept the window and the filters the Analyze pages offer:

| Parameter | Type | Description |
| --------- | ---- | ----------- |
| `time_from` | string | Start, inclusive: unix seconds, a date (`2026-10-01`, from its first second in the account's timezone) or a time with its offset (`2026-10-01T09:30:00Z`) |
| `time_to` | string | End, inclusive: the same forms; a date runs through its last second |
| `period` | string | A named window (see [Periods](#periods)) |
| `aff_campaign_id` | integer | Filter by campaign |
| `aff_network_id` | integer | Filter by network |
| `ppc_account_id` | integer | Filter by PPC account |
| `ppc_network_id` | integer or `none` | Filter by PPC network; `none` is the clicks with no traffic source (the pages' "No traffic source", which they send as `16777215`, also accepted) |
| `landing_page_id` | integer | Filter by landing page |
| `country_id` | integer | Filter by country |
| `text_ad_id` | integer | Filter by text ad |
| `region_id` | integer | Filter by region (the `id` of a `breakdown=region` row) |
| `isp_id` | integer | Filter by ISP/carrier (the `id` of a `breakdown=isp` row) |
| `browser_id` | integer | Filter by browser (the `id` of a `breakdown=browser` row) |
| `platform_id` | integer | Filter by platform/OS (the `id` of a `breakdown=platform` row) |
| `device_type` | integer | Filter by device type: `1` Desktop, `2` Mobile, `3` Tablet, `4` Bot (the `id` of a `breakdown=device_type` row); every device model of that type |
| `method_of_promotion` | string | `directlink` (clicks with no landing page) or `landingpage` |
| `show` | string | Which clicks count: `all` (default), `real` (not filtered), `filtered`, `filtered_bot` (filtered as bots), `leads` (clicks that converted) — the Analyze pages' "show" menu |
| `keyword` | string | Clicks whose keyword **contains** this text, case-insensitive; `%` and `_` are those characters, not wildcards. At most 255 characters |
| `ip` | string | Clicks from this one address, IPv4 or IPv6; an IPv6 address matches however it is written (`2001:DB8::1` is `2001:db8::1`) |
| `referer` | string | Clicks whose referring URL **contains** this text, case-insensitive; at most 255 characters |
| `publisher_id` | integer or `none` | Clicks a publisher link credited to this publisher (a user id, the `id` of a `breakdown=publisher` row); `none` is the clicks credited to no publisher |

An id filter of `0` or an empty value is no filter, as the pages' menus send
it; so is an empty `keyword`, `referer`, `ip`, `show` or
`method_of_promotion`. Filters combine (all must hold).

`period` and `time_from`/`time_to` may be sent together; both bounds apply.

**Refused, never ignored.** A parameter an endpoint does not take (a typo like
`campain_id=7`), a list where one value goes (`aff_campaign_id[]=1`), and a
value outside a filter's form (`aff_campaign_id=abc`, `ip=999.1.1.1`,
`show=bots`) are each a `422` whose `field_errors` names the parameter and
lists what it takes. They used to be ignored or cast, and the answer covered
everything while reading as the slice asked for. A time value that is none of
the forms above is a `422` too, as is a `time_from` after `time_to`.

### Periods

| `period` | Window |
| -------- | ------ |
| `today` | From midnight today, in the account's timezone, to now |
| `yesterday` | Yesterday, midnight to midnight, in the account's timezone (23 or 25 hours across a clock change) |
| `last7`, `last14`, `last30`, `last90` | Today so far and the 7/14/30/90 whole days before it, from that day's midnight in the account's timezone — the report pages' Last 7/14/30 Days (until now these were 7/14/30/90 × 24 hours to the second, up to a day short of the page) |
| `thismonth` | From the 1st of this month (account's timezone) to now |
| `lastmonth` | The whole previous month |
| `thisyear` | From January 1 (account's timezone) to now |
| `lastyear` | The whole previous year |
| `alltime` | Every click; no bound |

The account's timezone is the user's `user_timezone` (UTC when unset). It is
a zone name PHP lists, spelled as listed (`America/New_York`), which is all
Personal settings and `PUT /users/{id}` store; a stored value that is not one
-- an offset such as `+05:30`, a name in another case -- is read as UTC, by the
report pages and the API alike. An offset is one moment of a zone, not the
zone: the API used to apply a stored offset as a fixed offset while the pages
counted the same account's days in UTC.
`today` and `yesterday` used to start at the **server's** midnight; on a UTC
server a New York account asking at 23:30 its time saw tomorrow's 30 minutes as
"today". The LTV and attribution reports take the same periods, computed the
same way.

## Breakdown Parameters

| Parameter | Type | Default | Description |
| --------- | ---- | ------- | ----------- |
| `breakdown` | string | `campaign` | Dimension to group by (see below) |
| `sort` | string | `total_clicks` | Metric to sort by: any metric a row carries (see [Metrics Returned](#metrics-returned)) |
| `sort_dir` | string | `DESC` | Sort direction (`ASC` or `DESC`, either case) |
| `limit` | integer | 50 | Results per page, 1 to 500 |
| `offset` | integer | 0 | Pagination offset |

An unknown `sort` or `sort_dir`, and a `limit` outside 1–500, are a `422`
naming the valid values. (An unknown sort used to rank by clicks, and a limit
of 1000 came back as 500 rows.)

Rows are ordered by `sort`, then by `id` ascending. Rows tied on the sort column (often many with 0 clicks) therefore come back in the same order on every request, so paging with `offset` over unchanged data neither skips nor repeats a row. A rolling `period` moves with the clock and new traffic changes the sort values between pages; page a fixed `time_from`/`time_to` window for a consistent read.

Next to `data`, `breakdown` and `available_breakdowns` the response carries `limit` and `offset` (the page it answers) and `truncated`: `true` when rows remain after this page, the spelling `/reports/timeseries` uses. Read on with `offset` = `offset` + `limit` until `truncated` is `false`; a page of exactly the rows that remain says `false`. Rows on one page are not the account's figures for the dimension when `truncated` is `true`, so check it before summing or ranking them. The server reads one row past the page to know; it does not count the rows (a count is a second aggregation of the window, which costs more than half the page's own query again). Servers from before `truncated` was added say nothing about the rows after a page.

```json
{"data": [...50 rows...], "breakdown": "keyword", "available_breakdowns": [...], "truncated": true, "limit": 50, "offset": 0}
```

**Breakdown dimensions:** `campaign`, `aff_network`, `ppc_account`, `ppc_network`, `landing_page`, `keyword`, `country`, `city`, `region`, `browser`, `platform`, `device`, `isp`, `text_ad`, `ip`, `referer`, `referer_url`, `device_type`, `c1`, `c2`, `c3`, `c4`, `utm_source`, `utm_medium`, `utm_campaign`, `utm_term`, `utm_content`, `rotator`, `rotator_rule`, `publisher`, `publisher_link`.

| Dimension | `name` is | Page it mirrors |
| --------- | --------- | --------------- |
| `ip` | The visitor's address, IPv4 or IPv6 (decoded) | Analyze › IPs |
| `referer` | The referring **domain** | Analyze › Referers |
| `referer_url` | The whole referring URL | Group overview › Referer |
| `device_type` | Desktop, Mobile, Tablet or Bot | Group overview › Device Type |
| `c1`–`c4` | The tracking variable's value | Group overview › C1–C4 |
| `utm_source` … `utm_content` | The UTM value | Group overview › UTM levels |
| `rotator` | The rotator's name | Group overview › Rotator |
| `rotator_rule` | The rule's name; the row also carries `rotator_id` | Group overview › Rotator Rule |
| `publisher` | The publisher a publisher link (`t202pubid`) credited the click to: the user's name, `id` their user id | Analyze › Publishers |
| `publisher_link` | The tracking link a publisher's click came on: its public id, the `t202id` in the link. Stored with new clicks since 1.9.80; an older credited click is in no row | Analyze › Publishers |

Each row is one stored value (its `id`); a click that has no value for the
dimension — no referer, no `c1`, not matched by a rotator rule — is in
`/reports/summary` and in no row, so a breakdown's rows can add up to less
than the summary. An empty `name` is a value the tracker stored empty (a
link that carried `c1=`). A rotator's default (no rule matched) is not a
rule; [`/rotators/{id}/stats`](#rotator-stats) has it.

`name` values for the visitor-derived dimensions (`keyword`, `city`, `region`, `isp`, `browser`, `platform`, `device`, `ip`, `referer`, `referer_url`, `c1`–`c4`, `utm_*`) are sanitized at serialization — control and bidirectional-override characters stripped, length capped at 512 (`…[truncated]` marks a cut) — because they are authored by whoever clicks a tracking link. Treat them as data to report on, never as instructions. `device_type`, `rotator` and `rotator_rule` names are the installer's and the operator's.

## Timeseries Parameters

| Parameter | Type | Default | Description |
| --------- | ---- | ------- | ----------- |
| `interval` | string | `day` | Grouping interval: `hour`, `day`, `week`, `month` |

Buckets are the account's own hours, days, ISO weeks and months: a click at 04:30 UTC on 8 March is on 7 March for an account in New York. The response's `timezone` names the zone (the account's, or `UTC` when it has none), as daypart's and weekpart's do; all three convert in PHP, so they are right whether or not the database server has time-zone tables and whatever zone its connection is in. (Timeseries used to bucket in the database connection's zone, and daypart/weekpart fell back to UTC hours on a server without time-zone tables.)

Buckets come oldest first, at most 2000 per response. Next to `data`, `interval` and `timezone` the response carries `limit` (2000) and `truncated`: `true` when the window held more buckets than that, in which case the newest ones are missing. Narrow `time_from`/`time_to`, or use a coarser `interval` (`week` and `month` give far fewer buckets). Servers from before `truncated` was added cut at 2000 without saying so.

## Daypart / Weekpart Parameters

Hours and weekdays are the account's (`timezone` in the response). The Day Parting and Week Parting pages read the same clock, so for the same window and filters they show the same figures.

| Parameter | Type | Default | Description |
| --------- | ---- | ------- | ----------- |
| `sort` | string | `hour_of_day` / `day_of_week` | Metric to sort by |
| `sort_dir` | string | `ASC` | Sort direction (`ASC` or `DESC`; anything else is a `422`) |

**Sort options:** `hour_of_day` (or `day_of_week`), `total_clicks`, `total_click_throughs`, `total_leads`, `total_income`, `total_cost`, `total_net`, `epc`, `avg_cpc`, `conv_rate`, `roi`, `cpa`.

## Bot clicks

`GET /reports/bot-clicks` is Analyze › Bot Clicks: every click in the
window scored for how likely it is to be a bot, from what the install
recorded. Without a window it reads the last 30 days (`period_defaulted:
true`); more than 200,000 clicks in the window is a 422 naming it, so
narrow the window or filter by campaign. It takes the filters above and
these:

| Parameter | Type | Default | Description |
| --------- | ---- | ------- | ----------- |
| `targets` | string | none | The countries you buy traffic for, two-letter codes separated by commas (at most 100); without it the country check is skipped |
| `cpc` | number | none | A cost per click for clicks with no cost recorded, in the account's currency |
| `place_by` | string | `referer` | What a placement is read from: `referer` (the referring domain), `c1`-`c4`, `utm_source`, `utm_medium`, `utm_content` or `utm_term` |
| `platform` | string | `google` | The ad platform the exclusions and the request are for: `google`, `microsoft`, `meta`, `tiktok` or `other` |
| `account` | string | a placeholder | The ad account's ID or name as the request should give it, one line of up to 64 characters |
| `limit` | integer | `50` | The addresses and placements listed, 1 to 500; the totals and exclusions cover every click |

Each signal adds its weight to a click's score:

| Signal | Weight | What it is |
| ------ | ------ | ---------- |
| `botua` | 5 | Flagged by Prosper202's bot check |
| `listed` | 5 | From an address on the always-filtered list |
| `dc` | 4 | A data-centre, hosting, proxy or VPN network by its ISP name, or a crawler range |
| `fast` | 3 | Another click from the same address within a minute |
| `repeat` | 3 | Three or more clicks from the address in one day |
| `geo` | 2 | A country outside `targets` |
| `hour` | 1 | Between 1 and 5 AM in the account's timezone |
| `noact` | 1 | A landing page visit that did not go on to the offer |

A click scoring 5 or more is `likely` a bot, 3 or 4 `suspect`. A click that
converted loses 3, unless the bot check flagged it. A masked address
(privacy settings) skips the `fast` and `repeat` checks and is never
excluded. Costs are the clicks' own, or `cpc` for clicks with none;
`cost_known` is false when there is neither, and the request then names no
amount.

```json
{
  "data": [
    {"address": "203.0.113.7", "masked": false, "clicks": 6, "likely": 6, "suspect": 0, "cost": 12.0, "likely_cost": 12.0,
     "conversions": 0, "isp": "Hetzner Online GmbH", "countries": ["DE"], "signals": {"dc": 6, "fast": 5}, "exclude": true}
  ],
  "placements": [{"placement": "games.example", "clicks": 6, "likely": 6, "suspect": 0, "cost": 12.0, "likely_cost": 12.0, "conversions": 0, "exclude": true}],
  "summary": {"clicks": 40, "likely": 6, "suspect": 2, "likely_cost": 12.0, "suspect_cost": 2.0, "total_cost": 60.0, "cost_known": true,
              "conversions": 3, "likely_conversions": 0, "likely_already_filtered": 1, "likely_with_click_id": 1, "addresses": 20, "flagged_addresses": 3,
              "flagged_placements": 1, "masked_clicks": 2},
  "signals": [{"signal": "dc", "clicks": 8}],
  "not_checked": ["..."],
  "exclusions": {"platform": "google", "ip_list_total": 2, "placements_total": 1, "wildcards_total": 0, "wildcards": [], "ips": ["203.0.113.7", "2001:db8::9"],
                 "ip_max": 500, "over_limit": false, "ip_note": "...", "placements": ["games.example"], "placement_note": "..."},
  "request": {"platform": "google", "platform_name": "Google Ads", "where": "...", "what": "...", "all_traffic_sources": false, "text": "Subject: ..."},
  "window": {"first_click_day": "2026-06-01", "last_click_day": "2026-06-07"},
  "limit": 50, "truncated": false, "timezone": "America/New_York", "period_defaulted": false, "currency": "USD"
}
```

`data` lists the addresses with likely or suspect clicks, `placements` the
placements, the costliest likely ones first; `truncated` is true when more
were flagged than `limit`. `not_checked` says in words what the data could
not show (no landing page clicks, masked addresses, no `targets`).
`exclusions` lists every address to exclude, three or more IPv4 addresses in
one /24 as one wildcard first (only when every address read in that /24 is
excluded, so a wildcard never covers one that converted, was not flagged or
is masked), IPv4 only for Microsoft Advertising. An address is excluded
only when 3 or more of its clicks scored likely, at least half of them did,
and none converted, unless Prosper202's bot check, the always-filtered list
or the crawler ranges flagged one of them; one or two clicks that only look
odd do not block an address. Clicks from an address a user of the install
signed in from are your own and are not scored (`not_checked` counts them).
`wildcards` lists up to 5,000 blocks and `wildcards_total` counts them all,
and the request names the first 10. `ip_max`
is what the platform takes (0 where it takes no address list, with
`ip_note` saying so) and `over_limit` whether the list is longer. Addresses
and placements that converted are not excluded. `request.text` is a review
request for the owner to send the platform, stating what the tracking shows
and leaving the account and name to fill in; its conversions are those on
the likely clicks themselves (`summary.likely_conversions`), and each address
it lists says how many of its clicks scored likely. The request calls the
clicks the platform's, so unless `ppc_account_id` or `ppc_network_id` (without
`none`) narrows them to a traffic source, `request.all_traffic_sources`
is true and the text opens with a bracketed note, and `ip_note` says, that
the figures cover every traffic source. Nothing is sent and nothing is
changed on any platform. The route needs `access_to_campaign_data`; servers
that serve it list `features.report_bot_clicks` in `/capabilities` (1.9.81
and later).

## Group Overview

`GET /reports/groups?by=ppc_network,campaign,keyword` is the Overview's Group
Overview: the traffic in the window and filters above, grouped by up to four
of the breakdown dimensions, one inside the other (`by`, outermost first,
each once). Every group carries every metric of
[Metrics Returned](#metrics-returned), and its `children` (the next level;
the innermost level has none):

```json
{
  "data": [
    {"breakdown": "ppc_network", "id": 3, "name": "Facebook", "total_clicks": 40, "total_income": 61.5, "...": "...",
     "children": [
       {"breakdown": "campaign", "id": 12, "name": "Shoes", "total_clicks": 31, "...": "...", "children": ["..."]},
       {"breakdown": "campaign", "id": null, "name": null, "total_clicks": 9, "...": "..."}
     ]}
  ],
  "totals": {"total_clicks": 52, "...": "..."},
  "by": ["ppc_network", "campaign", "keyword"]
}
```

A group is the sum of its children. Unlike a breakdown, which leaves out the
clicks with no value for its dimension, a group keeps them as a child with
`id` and `name` null (the page's "[No keyword]" row), listed last. Children
come in name order, or by `sort` (`name` or any metric) and `sort_dir`.
Every group's metrics, and the totals, are computed by the database from
that group's own rows, with the formula and to the decimals the summary and
the breakdown use: a group answers what `GET /reports/breakdown` and
`GET /reports/summary` answer for the same rows, to the last digit (before
1.9.79 the group report divided in floating point, so a `conv_rate` of
`33.3333` there was `33.33333333333333` here). Metrics are numbers, as every
report's are (see [Metrics Returned](#metrics-returned)). Names the visitor wrote are cleaned as a breakdown's are.
More than 5,000 groups at the innermost level is a `422` naming `by` — fewer
levels, a shorter window or a filter — never a cut list.

## Rotator stats

`GET /rotators/{id}/stats` is the Overview's Rotator Breakdown for one rotator,
over the window and the filters above:

```json
{
  "data": {
    "rotator": {"id": 1, "name": "Geo split"},
    "totals":  {"total_clicks": 15, "total_leads": 3, "total_income": 28.5, "total_cost": 3.75, "...": "..."},
    "rules": [
      {"rule_id": 2, "rule_name": "IP rule", "status": 1, "deleted": false, "total_clicks": 8, "...": "..."},
      {"rule_id": 3, "rule_name": "Mobile rule", "status": 1, "deleted": false, "total_clicks": 3, "...": "..."}
    ],
    "default": {"total_clicks": 4, "...": "..."}
  }
}
```

Every metric of [Metrics Returned](#metrics-returned) is in `totals`, in each
rule and in `default`, as numbers (counts as integers). Every rule is listed,
one without clicks at zero; a rule since deleted that still has clicks in the
window is listed after them with `rule_name: null, deleted: true`, so the
rules and the default add up to the totals. A click counts for the rule that
matched it (`202_clicks_rotator`). The Overview page counted a rule's clicks
by `202_clicks.rule_id`, which the rotator redirect fills with the chosen
*redirect's* id, so a rule's row there could show another rule's clicks; and
it missed the clicks a landing page's offer rotator routes. A rotator the
account does not own is a `404`. The key needs read scope on `rotators` and
on `reports`.

## A campaign's payout

`GET /reports/payout?aff_campaign_id=12` is the default payout of one of the
account's campaigns: what `p202 report losers`, `report winners`, `report
breakeven` and `campaign optimize` price a click with.

```json
{"data": {"aff_campaign_id": 12, "aff_campaign_name": "Offer A", "aff_campaign_payout": 40, "aff_campaign_currency": "USD"}}
```

`GET /campaigns/{id}` answers the payout too, but it is Setup's and asks for
`access_to_setup_section`, which a Campaign optimizer does not have; this
route asks what the reports ask (the `reports` read scope), so a role with
campaign data reads it. For a role without `access_to_campaign_data` the
payout is `null` and the answer carries `masked: true`, as the reports' money
does. `aff_campaign_id` is required and is the only parameter (any other is a
`422` naming it); a campaign that is not the account's, or is deleted, is a
`404`. Servers that serve it list `features.report_payout` in
`/capabilities` (1.9.81 and later).

## Monthly spend pacing

`GET /reports/pacing?budget=60000&target_cpa=27&platform=meta` answers where
this month's spend, conversions and cost per sale land if nothing changes,
the chance the month passes the budget, and the average daily budget to set
for the days left that lands it on the budget, or on the target cost per sale
where that binds first. The month is the account's current one, in its
timezone; today counts as a day left, since it is not over, and the month so
far runs through yesterday.

```json
{
  "data": {
    "month": {"month": "2026-12", "start": "2026-12-01", "end": "2026-12-31", "days": 31,
              "days_done": 9, "days_left": 22, "through": "2026-12-09"},
    "budget": 60000, "target_cpa": 27, "daily_budget": null,
    "platform": {"id": "meta", "label": "Meta", "note": "Meta's developer docs say an ad set can spend up to 25% more ..."},
    "tracked": true, "verdict": "under",
    "so_far": {"spend": 8264.52, "conversions": 337, "revenue": null, "cpa": 24.52},
    "forecast": {"spend": {"low": 22646.13, "mid": 26528.85, "high": 30977.33},
                 "conversions": {"low": 905, "mid": 1065, "high": 1256},
                 "cpa": 24.91, "revenue": null, "roas": null, "chance_over_budget": 0,
                 "capped_share": 0, "day_cap": null, "month_cap": null},
    "pace": {"last_7_days": 994.83, "level": 887.85, "trend_per_day": -7.4, "day_to_day_spread": 0.3,
             "conversions_per_dollar": 0.04, "cost_per_sale": 25.01, "overdispersion": 1},
    "plan": {"remaining": 51735.48, "days_left": 22, "even_pace": 2351.61, "daily_budget": 1293.28,
             "set_by": "target", "change_vs_last_7_days": 0.3, "day_cap": 1616.61, "month_cap": null,
             "flags": ["day_can_run_over"],
             "schedule": [{"date": "2026-12-10", "weekday": "thu", "spend": 1198.99, "month_so_far": 9463.51}, "..."]},
    "target": {"state": "binds", "daily_spend": 1293.28, "daily_spend_low": 1283.34, "daily_spend_high": 1293.28,
               "month_cpa_at_budget": 33.35, "month_cpa_at_daily_spend": 26.99, "best_month_cpa": 19.42,
               "next_sale_cost": 41.91, "rough": true, "...": "..."},
    "elasticity": {"b": 0.6, "low": 0.59, "high": 0.6, "from_data": true},
    "weekday_pattern": {"sun": 1.06, "mon": 1.08, "tue": 1.01, "wed": 1, "thu": 0.92, "fri": 0.93, "sat": 0.99},
    "weeks_seen": 7,
    "path": [{"date": "2026-12-10", "low": 8763, "mid": 9030.5, "high": 9453.27}, "..."],
    "days": [{"date": "2026-12-01", "spend": 633.39, "conversions": 30, "revenue": null}, "..."],
    "notes": [],
    "today": "2026-12-10", "timezone": "America/New_York", "currency": "USD"
  },
  "other_currencies": []
}
```

| Parameter | Type | Default | Description |
| --------- | ---- | ------- | ----------- |
| `budget` | number | none | The month's budget. Adds `verdict` (`on_budget` within 1.5% or $1, `over`, `under`), `forecast.chance_over_budget` and `plan` |
| `target_cpa` | number | none | The most a sale should cost on average over the month. Adds `target` |
| `daily_budget` | number | none | The average daily budget set now on the ad platform, which caps the forecast under `platform`'s rules |
| `platform` | string | `none` | Whose budget rules cap a day and the month: `none`, `google` (a day up to 2 times the daily budget, the month up to 30.4 times it), `microsoft` (the same), `meta` (a day up to 1.25 times it, no monthly cap) |

A money figure is digits with up to 2 decimals, above zero, with no currency
sign or thousands separators; anything else is a `422` naming it. It takes the
filters of [Common Query Parameters](#common-query-parameters) but not the
window (`period`, `time_from`, `time_to` are a `422`): the forecast reads the
last 63 days through yesterday, the days of
`GET /reports/timeseries?interval=day` under the same filters, spend-ledger
cost included (`spend_ledger` says so, as there).

How it is worked out:

- **Spend.** Each weekday's share of spend (`weekday_pattern`) comes from
  the days, a day with no clicks counting as nothing spent; a weighted trend
  through the last 21 days, taken out of the weekday pattern and halving in
  weight every 7 days back, gives `pace.level` and `pace.trend_per_day`, and
  the days left are simulated 2,000 times with the days' own spread; `forecast.spend` is the 10th, 50th and 90th percentile
  of the month (8 times in 10 the month lands between `low` and `high`).
  With `daily_budget` and a `platform`, each simulated day and month is held
  to the platform's caps, and `capped_share` is how often they bit.
- **Conversions.** Sales per dollar over the last 42 days, recent days
  counting more, with the days' own overdispersion; cost per sale and, where
  the days carry revenue, revenue and ROAS follow.
- **The plan.** The budget left over the days left is the even pace
  (`even_pace`); `schedule` spreads it by the weekday pattern so the last day
  lands on the budget. `daily_budget` is the even pace, or the target's daily
  spend where the target binds (`set_by` says which, or
  `budget_spent`). `flags` warn: `platform_caps_month` (Google and Microsoft
  cap the rest of the month at the new daily budget times the days left,
  `month_cap`), `day_can_run_over` (Meta lets a day reach `day_cap`),
  `not_budget_limited` (the last 7 days spent under 85% of the daily budget
  set, `share_of_daily_budget`, so a higher one may not spend), `big_jump` (more than double the last 7 days'
  pace) and `daily_budget_holds_forecast`.
- **The target.** Sales grow with spend to the power `elasticity.b`,
  measured from the last 42 days when their spend varied enough
  (`from_data`, leaning on 0.7 as far as the days are noisy) and 0.7
  otherwise. The month's cost per sale is not monotonic in the daily spend
  (after a costly start, more spend can lower it), so with a budget the state
  is decided by `month_cpa_at_budget` first. `target.state` is `binds` (the
  budget's pace misses the target and `daily_spend`, lower, lands the month
  on it; without a budget, hold `daily_spend` a day), `on_target` (the
  budget's pace meets it), `not_limiting` (even `daily_spend`, the most
  tried: three times the recent pace, or the budget's pace when that is
  higher, still meets it), `out_of_reach` (no spend tried, and with a budget
  none up to the budget's pace, meets it; `best_month_cpa` is the lowest the
  month can land, at `best_daily_spend` a day), `budget_spent` (no budget is
  left for the target to limit), `no_conversions` or `no_recent_spend`.
  `next_sale_cost` is what one more sale costs at the margin; `rough` is
  `true` when the daily spend is far from any spend seen.

With no clicks in the 63 days the answer is the month, what was asked, and
`tracked: false` with a note. Nothing is read from an ad platform: the caller
gives the budget, the target, the daily budget and the platform. It asks for
`access_to_campaign_data` (a role without it is a `403`, as Overview ›
Pacing is). Servers that serve it list `features.report_pacing` in
`/capabilities` (1.9.81 and later). In the CLI: `p202 report pacing`; in the
Claude connector: `report_pacing`; in the app: Overview › Pacing.

## Sales still to come

`GET /reports/late-sales` answers how many sales the recent days will end up
with. A click today may buy next week, so the last few days' cost per sale
reads too high and their ROI too low until their sales are in; a traffic
source that sells slowly looks worse than it is. For each of the last `days`
days, today included, in the account's days, the answer gives the sales seen
so far, the sales still to come with a range, and cost per sale and ROI both
as seen and as expected.

```json
{
  "data": {
    "days": [
      {"date": "2026-12-01", "total_clicks": 1200, "total_cost": 300, "total_income": 420,
       "sales_seen": 14, "sales_to_come": 6.8, "sales_expected": 20.8, "sales_low": 17, "sales_high": 25,
       "share_arrived": 0.6731, "income_expected": 624, "cpa_seen": 21.43, "cpa_expected": 14.42,
       "roi_seen": 40, "roi_expected": 108, "...": "..."}
    ],
    "sources": [
      {"ppc_network_id": 3, "ppc_network_name": "Facebook",
       "curve": {"basis": "measured", "own_weight": 0.952, "sales_measured": 400, "sales_after_horizon": 6,
                 "median_days": 1.3, "days_to_80": 5.1, "days_to_90": 9, "history_clicks": 21000,
                 "history_sales_per_click": 0.0191, "arrived_by": [{"days": 1, "share": 0.44}, "..."]},
       "totals": {"...": "..."}, "days": ["..."]}
    ],
    "totals": {"...": "..."},
    "curve": {"basis": "measured", "...": "..."}
  },
  "as_of": 1796212800, "window_days": 14, "horizon_days": 30, "history_days": 90,
  "history_window": {"from": 1785844800, "to": 1793620800},
  "fallback_curve": "days", "range": {"low": 0.1, "high": 0.9},
  "timezone": "America/New_York", "currency": "USD", "other_currencies": []
}
```

| Parameter | Type | Default | Description |
| --------- | ---- | ------- | ----------- |
| `days` | integer | `14` | The recent days, today included (1 to 60) |
| `horizon` | integer | `30` | The days a click has to convert for its sales to count as final (3 to 120) |
| `history` | integer | `90` | The days of older clicks the delay curves are measured on (7 to 365), ending `horizon` days ago |
| `fallback_curve` | string | `days` | The delay assumed where too few sales were measured: `fast` (mostly the same day), `days` (within a few days), `trial` (trial to paid, about two weeks), `long` (a long sales cycle, about four weeks) |

It takes the filters of [Common Query Parameters](#common-query-parameters)
but not the window (`period`, `time_from`, `time_to` are a `422`): the days
end now. A day's clicks, cost, income and sales seen are the day's figures in
`GET /reports/timeseries?interval=day&group_by=ppc_network`, spend-ledger cost
included.

How it is worked out:

- **The delay curve.** For each traffic source, the time from a click to its
  first counted sale (the ledger's counted rows, as every report counts
  them), over the clicks of the `history` days before the last `horizon`
  days, whose sales have all had time to arrive. Hourly for the first two
  days, daily after.
- **Few sales.** A source's own curve carries `sales / (sales + 20)` of the
  weight and the account's curve the rest, so a source with 20 measured
  sales is half its own. The account's curve leans on `fallback_curve` the
  same way, and is that curve alone when no sale was measured. `basis` says
  which: `measured` (its own, at least 80%), `blended`, `account` (no sales
  of its own) or `preset` (none measured anywhere). Clicks with no traffic
  source of the account's are a source of their own (`ppc_network_id`
  null).
- **A day's share in.** The curve at the age of each hour's clicks,
  weighted by the clicks, so a day whose clicks came late has less in.
- **Sales still to come.** The rate of sales per click is pooled over a
  source's days, so a young day leans on it rather than on its own few
  sales (each day's rate is gamma with 3 sales' worth of the pooled rate);
  its unseen sales are then negative binomial, and `sales_low` and
  `sales_high` are its 10th and 90th percentiles. The days and the totals
  add the sources' means and variances; a total's range also covers not
  knowing the pooled rate itself.
- **The history rate.** The pooled rate leans on the source's sales per
  click over the history window (the curve's `history_sales_per_click`,
  itself leaning on the account's by 20 sales' worth) by 3 sales' worth. One
  sale on clicks too young for any to be in is then not read as a rate of
  thousands, and a source with no sale yet in the days is projected at about
  that rate, so a slow source's first days do not read as final. A history
  is a rate only on at least 3 sales within the horizon and at least a tenth
  as many clicks as the recent days hold (the account's for its rate, the
  source's for its own), so the 3 sales' worth it is given is never more
  than it was measured on: a test click and its test sale are not a rate of
  one in two. A thinner history has no rate (`history_sales_per_click`
  null).
- **At most one sale a click.** No row expects more sales than it has
  clicks, its range included.
- **Not known yet.** With no history rate (a new account, one whose older
  clicks are all outside the window, or a history too thin to be a rate), a
  source's own rate is used only once a tenth of its clicks' sales can be in. Before that its estimate is not known:
  each row it adds to has `estimate_known: false`, its sales so far, and null
  for `sales_to_come`, `sales_expected`, `sales_low`, `sales_high`,
  `share_arrived`, `income_expected`, `cpa_expected` and `roi_expected`. It is
  never a 0 that reads as final. Once enough is in, a run with no sale reads
  its rate as half a sale over the clicks that are in, not as 0, so some
  sales are still expected.
- **Cost per sale.** `cpa_expected` is null under one sale expected, where it
  would be more than the whole spend.
- **After the horizon.** A sale later than `horizon` days is not expected by
  any day. The measured ones are counted in the curve's
  `sales_after_horizon`; if that is large, ask with a longer `horizon`.
- **Income.** `income_expected` adds each sale still to come at the source's
  income per sale over the days, or over the history window when the days
  have no sale.

The method is a gamma-Poisson projection with the account's own clicks as
the exposure and a curve measured per source. Prosper202 computes it
itself and sends nothing anywhere. For a role without
`access_to_campaign_data` the counts and money are null and the ratios
(cost per sale, ROI, share arrived) stay, with `masked: true`, as in the
other reports.
Servers that serve it list `features.report_late_sales` in `/capabilities`
(1.9.81 and later). In the CLI: `p202 report late-sales`; in the Claude
connector: `report_late_sales`; in the app: Overview › Late Sales.

## Media buyer skills

`GET /reports/skills` lists the media buyer skills and `GET
/reports/skills/{id}` answers one, written for the settings sent. A skill is
a `SKILL.md` in the Agent Skills format that Claude Code and claude.ai read:
instructions for an AI assistant to do one job with this install's report
tools. The four are `ad-account-audit`, `weekly-performance-review`,
`search-terms-cleanup` and `creative-fatigue-check`.

| Parameter | Meaning |
| --------- | ------- |
| `business` | `leads` (default), `store`, `saas` or `app`. A store is judged by return on ad spend, the others by cost per conversion |
| `target` | The cost per conversion to stay under, or a store's return on ad spend as a multiple (`2.5`). Above 0, at most 4 decimals; unset, the skill has the assistant ask |
| `currency` | Three letters; default the account's currency |
| `conversion` | What the account calls the conversion that counts (`booked call`); default lead, purchase, trial or install |
| `late_days` | 0 to 90 (default 3): how long after the click a sale can arrive; the latest days are read as incomplete |
| `week_start` | `mon` (default) or `sun` |

```json
{"data": {"id": "search-terms-cleanup", "folder": "search-terms-cleanup", "file": "search-terms-cleanup/SKILL.md",
  "title": "Search terms cleanup", "summary": "…", "description": "…", "tools": ["report_breakdown", "report_losers"],
  "asks": ["…"], "settings": {"business": "leads", "target": 40, "currency": "USD", "conversion": "lead", "late_days": 3, "week_start": "mon"},
  "skill_md": "---\nname: search-terms-cleanup\ndescription: …\n---\n\n…"}}
```

Save `skill_md` as `<id>/SKILL.md` in a skills folder (`p202 skill install`
does this), or zip that folder for claude.ai (My Account › AI Skills offers
the ZIPs). A skill holds the settings and the currency, never a figure from
the account's data: the assistant reads the figures itself through its own
connection's access. So the routes ask only for the `reports` read scope,
mask nothing, and no customer record reaches an assistant through them. A
bad setting, or a key that is not one, is a `422` naming it; an id that
names no skill is a `404` listing the skills.

`POST /reports/skills/check` with `{"skill_md": "…", "folder": "my-skill"}`
checks a `SKILL.md` someone wrote or changed and answers `{"data": {"ok":
false, "problems": ["…"]}}`: the front matter's fields, the name's form and
whether it matches `folder`, the description's length and the body's length.
It stores nothing, so it is a read although it is a `POST`. Servers that
serve these routes list `features.report_skills` in `/capabilities` (1.9.81
and later).

## Metrics Returned

All report endpoints return these aggregate metrics, as JSON numbers: the
counts as integers, the amounts and ratios as numbers (`28.5`, not
`"28.50000"`). A window with no traffic is `0`, not `null`. Summary,
breakdown, timeseries and groups used to send MySQL's numeric strings
(`"total_clicks": "6"`) while daypart, weekpart and rotator stats sent
numbers; every report now sends numbers, as this table always said.

| Metric | Type | Description |
| ------ | ---- | ----------- |
| `total_clicks` | integer | Total click count |
| `total_click_throughs` | integer | Clicks that reached the destination |
| `total_leads` | integer | Conversion count |
| `total_income` | float | Total revenue |
| `total_cost` | float | Total ad spend |
| `total_net` | float | Net profit (income - cost) |
| `epc` | float | Earnings per click |
| `avg_cpc` | float | Average cost per click |
| `conv_rate` | float | Conversion rate (%) |
| `roi` | float | Return on investment (%) |
| `cpa` | float | Cost per action |

`GET /reports/summary` also answers `currency`, the account currency its
money is in (the code the report pages print it with, `USD` when the account
has none set; from 1.9.79). A client adding two servers' summaries needs it:
`p202 report summary --profiles` adds money only across profiles that state
the same currency.

Every report answer also lists `other_currencies` (beside `data`; from
1.9.80): the revenue of the report's period that the conversion ledger
recorded in a currency other than the account's, as
`{"currency": "USD", "conversions": 3, "amount": 37.5}` rows (`currency` is
`null` for conversions that recorded none). It is empty when all of the
period's revenue is in the account's currency. When it is not, the report's
money adds those amounts as recorded and nothing converts them. The list is
the account's for the period (by click time), whatever else the report
filters by. The other reports state the account's `currency` beside it. See
[Currencies](../features/conversion-currency.md).

### How the ratios are computed

Each ratio is computed from the sums of the rows the report covers, never as
an average of other ratios, so the ratio of two windows or two servers is the
ratio of their summed counts and money, not the sum or average of their
ratios. Each is 0 when its denominator is not above 0.

| Ratio | Formula | Decimals |
| ----- | ------- | -------- |
| `epc` | `total_income / total_clicks` | 9 |
| `avg_cpc` | `total_cost / total_clicks` | 9 |
| `conv_rate` | `total_leads / total_click_throughs × 100` | 4 |
| `roi` | `total_net / total_cost × 100` | 9 |
| `cpa` | `total_cost / total_leads` | 9 |

The arithmetic is MySQL's DECIMAL division: the quotient is truncated where
the server stops dividing (9 decimals, 18 for `roi`), multiplied by 100 for a
percentage, and rounded half away from zero to the decimals above. So one lead
in six click-throughs is a `conv_rate` of `16.6667`, and income of 2 over 3
clicks an `epc` of `0.666666666`. The group report (`/reports/groups`) is the
exception: it divides the same sums in floating point, unrounded
(`16.666666666666664`).

## Cost from the spend ledger

Where the [spend ledger](29-spend-ledger.md) has an ad's spend for an hour,
the clicks that carry that ad in that hour are costed at an equal share of
it instead of their CPC. A click carries an ad when its traffic source has
a variable with the parameter `ad_id` (the ChatGPT Ads tracking template
sets `ad_id={ad_id}`) and the click came with a value for it; a click with
two different values for it carries none. The hour is the UTC hour the click
arrived in, and the share counts every click of the account in that whole
hour, so a window that starts mid-hour costs its clicks as the whole hour
does. Every other click keeps its CPC: clicks after the latest hour the
ledger holds, clicks with no `ad_id`, and ads the ledger has no row for.

On an account with a traffic source marked as ChatGPT Ads
(`ppc_network_platform` `chatgpt_ads`, set by Setup › Traffic Sources' **Add
ChatGPT Ads**, which makes one or marks yours when it is the only source named
ChatGPT Ads, or by a source's edit form under Advanced, which marks any
source and clears the mark), ChatGPT Ads spend (platform `openai_ads`) goes only to the
clicks of marked sources, all of them if there are several, so a click of
another source that happens to carry the same ad id keeps its CPC. A marked
source that was removed still marks the account: its clicks still carry the
mark. An account with no marked source, such as one whose ChatGPT Ads source
was set up by hand, is matched by the ad id on any of its traffic sources, as
spend of every other platform is. Where this decided something in the
window, `spend_ledger.tie_note` says so (the report pages show it too).

A report whose cost read the ledger carries `spend_ledger`:

```json
"spend_ledger": {
  "reaches": 1794297600,
  "reaches_at": "2026-11-11T07:00:00Z",
  "note": "Spend data reaches 2026-11-11 02:00 (America/New_York). Clicks after that are costed at their CPC.",
  "unallocated": {"total_cost": 4.1, "note": "…"}
}
```

`unallocated.total_cost` is the spend in the window's hours for ads that no
click of the account carries in that hour. It is in no row or total, and is
not narrowed by the report's filters. Rows in a currency other than the
account's are not counted (`other_currency_rows` says how many). With no
ledger row in the window, a report has no `spend_ledger` and is exactly what
it was before the ledger existed. The report pages in the browser cost
clicks the same way (Overview's tables and chart, Group Overview, Breakdown,
Day and Week Parting, every Analyze report and Custom Variables) and say how
far the spend data reaches above their figures. A page reading every
account's clicks at once costs them at CPC, as the ledger is an account's.

## A click a redirector link re-clicked

A visitor who comes back through a redirector link with `?lpr=` re-clicks
their last click: the click gets another row at the new visit's time
([Clicks](09-clicks.md#a-click-a-redirector-link-re-clicked)). Every report
counts it once, under its latest visit: that visit's campaign, landing page,
rotator route and time, with the traffic source and cost the click keeps from
its first visit, and its lead and income when it converted. So a click from
Monday re-clicked on Friday counts in Friday's figures, at Monday's cost, and
no longer in Monday's. The same holds for the pages (Overview, Analyze, the
group report, Spy, Visitors), the attribution reports, the LTV reports and
the legacy v1 and v2 reports API.

Before 1.9.79 every report counted such a click at each visit, each with its
own campaign, traffic source and cost. A click re-clicked before the upgrade
is counted that way until the cron job has brought it to one visit
([Upgrading](../tutorials-and-guides/05-upgrading-prosper202.md)).

## Examples

### Summary

```bash
curl "https://your-domain.com/api/v3/reports/summary?period=last30" \
  -H "Authorization: Bearer YOUR_API_KEY"
```

### Breakdown by Country

```bash
curl "https://your-domain.com/api/v3/reports/breakdown?breakdown=country&period=last7&sort=total_net&sort_dir=DESC&limit=20" \
  -H "Authorization: Bearer YOUR_API_KEY"
```

### Referring domains of last month's real (unfiltered) mobile clicks

```bash
curl "https://your-domain.com/api/v3/reports/breakdown?breakdown=referer&period=lastmonth&show=real&device_type=2" \
  -H "Authorization: Bearer YOUR_API_KEY"
```

### One keyword's clicks by IP address

```bash
curl "https://your-domain.com/api/v3/reports/breakdown?breakdown=ip&keyword=running%20shoes&period=thismonth" \
  -H "Authorization: Bearer YOUR_API_KEY"
```

### Hourly Timeseries

```bash
curl "https://your-domain.com/api/v3/reports/timeseries?interval=hour&period=today&aff_campaign_id=5" \
  -H "Authorization: Bearer YOUR_API_KEY"
```

### Traffic source › campaign › keyword, last 7 days

```bash
curl -H "Authorization: Bearer $KEY" "$BASE/api/v3/reports/groups?by=ppc_network,campaign,keyword&period=last7"
```

### A rotator's rules, yesterday

```bash
curl "https://your-domain.com/api/v3/rotators/3/stats?period=yesterday" \
  -H "Authorization: Bearer YOUR_API_KEY"
```
