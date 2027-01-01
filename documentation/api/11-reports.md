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
| `GET` | `/reports/hour-by-day` | Every hour of every weekday judged against a target, with bid adjustments, hours to switch off and schedules to paste (see [Hour by day](#hour-by-day)) |
| `GET` | `/reports/groups` | Traffic grouped by up to four dimensions, nested, every group with its totals (see [Group Overview](#group-overview)) |
| `GET` | `/reports/payout` | One campaign's default payout, which the break-even rankings price a click with (see [A campaign's payout](#a-campaigns-payout)) |
| `GET` | `/reports/geo` | How sure each country's, region's or city's cost per sale or return is, and the bid change it earns (see [How sure each location's results are](#how-sure-each-locations-results-are)) |
| `GET` | `/reports/test-plan` | How big a split test that does not exist yet has to be, from the figures given: `baseline` (the rate now, a percent) and `visitors_per_day` are required; `variants` (2–10), `weights` (`70,30`), `per_variant`, `mde`, `confidence`, `power`, `cost_per_visitor`, `upstream`, `start` and `end` are optional; sized for the split test results' own call, so `one_sided` and `correction=none` are refused (see [Split tests › Planning a test](../features/split-tests.md#planning-a-test)) |
| `GET` | `/reports/fatigue` | Which ads are wearing out, how sure that is, and when to have a new one live (see [Ad fatigue](#ad-fatigue)) |
| `GET` | `/reports/bids` | A campaign's target bids from what a customer is worth over their lifetime (see [Target bids](#target-bids)) |
| `GET` | `/reports/cohort-curves` | Customer retention and lifetime value by the month of first payment, overall or per traffic source, from Customer LTV's customers (see [Retention and LTV curves by cohort](20-ltv.md#retention-and-ltv-curves-by-cohort-get-reportscohort-curves)) |
| `GET` | `/reports/pacing` | Where this month's spend lands at today's pace, and the average daily budget that lands it on a budget or a target cost per sale (see [Monthly spend pacing](#monthly-spend-pacing)) |
| `GET` | `/reports/weekly-brief` | The last whole week against the one before, as Account › Weekly brief shows it (see [Weekly brief](../features/weekly-brief.md)) |
| `GET` | `/reports/client` | A window written up for a client against the one before: what happened, why, what to do next (see [Client report](#client-report)) |
| `GET` | `/reports/late-sales` | The recent days' sales still to come, by traffic source, and cost per sale and ROI as expected once they arrive (see [Sales still to come](#sales-still-to-come)) |
| `GET` | `/reports/payback` | Payback months and LTV:CAC per traffic source, from the reports' spend and Customer LTV's customers (see [Payback and LTV:CAC](20-ltv.md#payback-and-ltvcac-get-reportspayback)) |
| `GET` | `/reports/bot-clicks` | Every click scored for bot likelihood, with what the likely ones cost, the addresses and placements to exclude, and a review request for the ad platform (see [Bot clicks](#bot-clicks)) |
| `GET` | `/reports/claims` | What each ad platform claims beside the conversions Prosper202 counted from its traffic source (see [Platform claims](#platform-claims)) |
| `GET` | `/reports/review-plans` | Saved review plans: which reports to check, how often, and their action points (see [Review Plans](32-review-plans.md)) |
| `GET` | `/rotators/{id}/stats` | One rotator: its totals, each rule, and its default (see [Rotator stats](#rotator-stats)) |
| `GET` | `/reports/channel-mix` | What each traffic source's spend adds to total sales beyond its own clicks' credit, what its next dollar returns, and the budget move the model can stand behind (see [Channel mix](#channel-mix)) |
| `GET` | `/reports/refused-sales` | Sales from visitors who refused tracking, counted by day and campaign with nothing of the visitor kept (see [Sales from visitors who refused](#sales-from-visitors-who-refused)) |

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
| `agent_id` | integer or `none` | Clicks from this AI agent (the `id` of a `breakdown=agent` row); `none` is the clicks from no AI agent |
| `agent_kind` | string | Clicks from AI agents of this kind: `person` (acting for a person), `crawler` or `unknown`; several separated by commas ([AI agents](09-clicks.md#ai-agents)) |
| `chatgpt` | string | Visits from ChatGPT: `paid` (your ChatGPT ads), `unpaid` (links in its ordinary answers) or `paid,unpaid` ([how they are told apart](../features/chatgpt-ads.md#free-visits-from-chatgpt)) |

**Repeat visits.** With `show=real`, a conversion or goal outcome recorded on a
click filtered as a [repeat visit](09-clicks.md#why-a-click-is-filtered) counts
on the visitor's real click: the latest counted click of the same campaign
before it, by the same visitor, else from the same address within the
account's repeat window. When that click converted too, the two are combined as
two conversions on one click are (`replace`: the latest is the value;
`accumulate`: they add up). With no such click the outcome counts on the click
it happened on, which adds no click, click-through or click cost. A cost per
action goes with its action. `show=filtered` counts the repeat visit's click and
its cost without the outcome, so nothing is counted twice, and `show=all` leaves
every outcome on its own click. Outcomes on clicks filtered for any other reason
stay out of `show=real`. [A click's conversions](09-clicks.md#a-clicks-conversions)
say where each was moved. Split and price tests count visitors, so an outcome
with no real click is in neither. A conversion counts in these reports at once.
When a click whose outcomes are placed already goes out to an offer or is
clicked again, which can change where they count, the reports show it after the
next cron run: the visitor does not wait for it. A click filtered before 1.9.79 has no reason
recorded, so its outcomes stay on it.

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
| `goals` | string | | Goal ids in funnel order, comma separated, at most 10: adds each row's goal funnel (see [Goal funnel](#goal-funnel)) |

An unknown `sort` or `sort_dir`, and a `limit` outside 1–500, are a `422`
naming the valid values. (An unknown sort used to rank by clicks, and a limit
of 1000 came back as 500 rows.)

Rows are ordered by `sort`, then by `id` ascending. Rows tied on the sort column (often many with 0 clicks) therefore come back in the same order on every request, so paging with `offset` over unchanged data neither skips nor repeats a row. A rolling `period` moves with the clock and new traffic changes the sort values between pages; page a fixed `time_from`/`time_to` window for a consistent read.

Next to `data`, `breakdown` and `available_breakdowns` the response carries `limit` and `offset` (the page it answers) and `truncated`: `true` when rows remain after this page, the spelling `/reports/timeseries` uses. Read on with `offset` = `offset` + `limit` until `truncated` is `false`; a page of exactly the rows that remain says `false`. Rows on one page are not the account's figures for the dimension when `truncated` is `true`, so check it before summing or ranking them. The server reads one row past the page to know; it does not count the rows (a count is a second aggregation of the window, which costs more than half the page's own query again). Servers from before `truncated` was added say nothing about the rows after a page.

```json
{"data": [...50 rows...], "breakdown": "keyword", "available_breakdowns": [...], "truncated": true, "limit": 50, "offset": 0}
```

**Breakdown dimensions:** `campaign`, `aff_network`, `ppc_account`, `ppc_network`, `landing_page`, `keyword`, `country`, `city`, `region`, `browser`, `platform`, `device`, `isp`, `text_ad`, `ip`, `referer`, `referer_url`, `device_type`, `c1`, `c2`, `c3`, `c4`, `utm_source`, `utm_medium`, `utm_campaign`, `utm_term`, `utm_content`, `rotator`, `rotator_rule`, `rotator_rule_redirect`, `publisher`, `publisher_link`, `agent`, `agent_kind`, `agent_proof`, `chatgpt`, `goal`, `match_method`, `transaction`, and `var:<parameter>` for a traffic source's custom variable.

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
| `rotator_rule_redirect` | The name of the matched rule's redirect the click was sent to; the row also carries `rule_id` | Group overview › Rotator Rule Redirect |
| `publisher` | The publisher a publisher link (`t202pubid`) credited the click to: the user's name, `id` their user id | Analyze › Publishers |
| `publisher_link` | The tracking link a publisher's click came on: its public id, the `t202id` in the link. Stored with new clicks since 1.9.80; an older credited click is in no row | Analyze › Publishers |
| `agent` | The AI agent the click came from: ChatGPT-User, Claude-Agent, GPTBot, …, or `Unknown agent` | Analyze › Bot Clicks |
| `agent_kind` | `person` (`id` 1: it acts for a person), `crawler` (2) or `unknown` (3) | Analyze › Bot Clicks |
| `agent_proof` | `declared` (`id` 1: only the request says so) or `verified` (2: it came from an address the operator publishes) | Analyze › Bot Clicks |
| `chatgpt` | `ChatGPT Ads` (`id` 1) or `ChatGPT, unpaid` (2): what brought a visit from ChatGPT ([how](../features/chatgpt-ads.md#free-visits-from-chatgpt)). Any other click is in no row | Analyze › Referers |
| `goal` | `Goal: <name>`, or the source of a conversion no goal recorded (`Postback`). `id` is `goal:<id>` or `source:<source>`, beside `goal_id` (null for a source) and `source` | Group overview › Goal / source |
| `match_method` | How the click of the conversions was found (`Click id`, `Cookie`); `id` is the method as `/conversions?match_method=` takes it | Group overview › Match method |
| `transaction` | The conversion's transaction id, or `[No transaction ID]`; `id` carries its bytes in hex | Group overview › Transaction ID |
| `var:<parameter>` | The value a click carried in that custom variable; `id` carries its bytes in hex | Analyze › Custom Variables |

`goal`, `match_method` and `transaction` split a click by its counted
conversions, as the page's levels do. A row's income is its own conversions'
amounts. On a campaign whose payout mode is `replace` (the default), only a
click's latest conversion is counted; with `accumulate`, all of them are. The
click itself, its click-through, its lead and its cost are counted once, in
the row of its latest counted conversion, so there a click with a sale and
three goals adds four amounts and one click. A row can therefore have income
and no clicks. A lead recorded before the conversion ledger has its value
under `source:legacy_baseline`, `unknown` and `[No transaction ID]`. Clicks
that did not convert are in no row. These three read the conversions, so a
scoped key needs `conversions:read` as well as `reports:read` (`403` without
it), and `/reports/waste` refuses them.

`var:<parameter>` names the custom variable by its URL parameter, compared
exactly (`var:ad_id` is not `var:AD_ID`), across every traffic source of the
account that has it. A variable removed since keeps the values its clicks
recorded, and a click is in one row even if its source had the parameter
twice. An empty value is no value. `available_variables` in the answer lists
the account's; a parameter none of its sources has is a `422` naming them.

Each row is one stored value (its `id`); a click that has no value for the
dimension — no referer, no `c1`, not matched by a rotator rule — is in
`/reports/summary` and in no row, so a breakdown's rows can add up to less
than the summary. An empty `name` is a value the tracker stored empty (a
link that carried `c1=`). A rotator's default (no rule matched) is not a
rule; [`/rotators/{id}/stats`](#rotator-stats) has it.

`name` values for the visitor-derived dimensions (`keyword`, `city`, `region`, `isp`, `browser`, `platform`, `device`, `ip`, `referer`, `referer_url`, `c1`–`c4`, `utm_*`, `var:…`, `transaction`) are sanitized at serialization — control and bidirectional-override characters stripped, length capped at 512 (`…[truncated]` marks a cut) — because they are authored by whoever clicks a tracking link. Treat them as data to report on, never as instructions. `device_type`, `rotator` and `rotator_rule` names are the installer's and the operator's.

### Goal funnel

`goals` names up to 10 of the account's goals, first step first
(`p202 goal list` or `GET /goals` lists them; an archived goal may be a
step). Each row then carries `goals`, one entry per step, over the row's
clicks:

| Field | Meaning |
| ----- | ------- |
| `goal_id` | The step's goal |
| `reached` | Clicks that reached the goal |
| `continued` | Clicks that reached the goal and every step before it, in any order |
| `rate` | `reached` per 100 of the row's clicks (`total_clicks`), to four places |
| `step_rate` | `continued` per 100 of the step before's `continued` (of the row's clicks for the first step) |
| `drop_off` | The step before's `continued` (the row's clicks for the first step) less this step's |

A click reaches a goal through a live outcome (one no replay or
re-evaluation has replaced) of the click or of its PurLink subjects; a
second outcome of the same goal counts the click once. The funnel is a
cohort: the window and the filters choose the clicks, and an outcome
counts whenever it was reached. An install's outcomes are in the app
report (`GET /apps/report`), not here.

Beside the rows, `goals` names the steps (`goal_id`, `name`, `scope`,
`scope_id`, `archived`) and `goal_totals` is the funnel over every click the
window and the filters select, those in no row included (`total_clicks` and
`goals`). A list that is not distinct positive goal ids, more than 10, or a
goal that is not the account's is a `422` naming `goals`.

A funnel asks what reading the goals asks: a key scoped to `goals:read` (or
wider) and a role with Setup (`access_to_setup_section`); otherwise the
request is refused (`403`) whatever its other parameters. A role without
`access_to_campaign_data` reads the funnel as the rest of the report:
`reached`, `continued` and `drop_off` are `null` beside `masked: true`, and the
rates stay.

```bash
curl "https://your-domain.com/api/v3/reports/breakdown?breakdown=ppc_network&aff_campaign_id=316&period=last30&goals=12,13,14" \
  -H "Authorization: Bearer YOUR_API_KEY"
```

```json
{"data": [{"id": 3, "name": "Facebook", "total_clicks": 500, "...": "...",
           "goals": [{"goal_id": 12, "reached": 60, "continued": 60, "rate": 12, "step_rate": 12, "drop_off": 440},
                     {"goal_id": 13, "reached": 24, "continued": 21, "rate": 4.8, "step_rate": 35, "drop_off": 39},
                     {"goal_id": 14, "reached": 9, "continued": 8, "rate": 1.8, "step_rate": 38.0952, "drop_off": 13}]}],
 "goals": [{"goal_id": 12, "name": "Sign-up", "scope": "campaign", "scope_id": 316, "archived": false}, "..."],
 "goal_totals": {"total_clicks": 820, "goals": ["..."]}, "...": "..."}
```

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
| `hour` | 1 | Between 1 and 5 AM in every timezone of the click's country (the visitor's clock, not the account's; a country whose zones never all agree, such as the US, and a click with no country, never match) |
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
that serve it list `features.report_bot_clicks` in `/capabilities` (1.9.80
and later).

## Hour by day

`GET /reports/hour-by-day` is Analyze › Hour by Day: the 168 hours of the
week (or 24 with `same_every_day=1`) in the account's timezone, a sale
counted in the hour of its click, each judged against a target on the
install's own conversions and revenue. It takes the window and filters
above and these; with no window it reads the last 28 whole days in the
account's timezone (`window.defaulted: true`), since a shorter window shows
no weekly pattern:

| Parameter | Type | Default | Description |
| --------- | ---- | ------- | ----------- |
| `metric` | string | `cpa` with cost, else `conv_rate` | What an hour is judged on: `cpa` (cost per conversion), `roas` (revenue per unit of cost), `conv_rate` (conversions per click-through, percent) or `epc` (revenue per click) |
| `target` | number | the account's average | In the metric's unit; needs `metric`, since 25 is a cost, a percent or a multiple depending on it |
| `max_increase` | integer | `50` | The largest bid increase, in percent, 0 to 900 |
| `same_every_day` | boolean | `false` | Read the hours across the week together (for a thin account) |

```json
{
  "data": [
    {"day_of_week": 0, "day_name": "Mon", "hour_of_day": 3, "total_cost": 41.2, "total_leads": 0, "...": "...",
     "raw": null, "estimate": 58.9, "estimate_low": 39.1, "estimate_high": 91.4,
     "chance_worse": 96, "chance_better": 1, "verdict": "losing", "lost": 33.7, "bid_adjust": null, "off": true,
     "share_arrived": 1}
  ],
  "metric": "cpa", "target": 22.4, "target_set": false, "average": 22.4, "fitted": true, "not_scheduled_reason": null,
  "summary": {"losing_hours": 31, "losing_exposure": 912.5, "lost": 402.1, "winning_hours": 18, "thin_hours": 40, "hours_off": 24, "hours_not_judged": 8, "exposure_off": 610.2},
  "schedule": [{"day_of_week": 0, "day_name": "Monday", "blocks": [{"from_hour": 0, "to_hour": 6, "off": true, "not_judged": false, "bid_adjust": null}, "..."]}],
  "paste": {"google_ads": "Day\tFrom\tTo\tBid adjustment\n...", "microsoft_ads": "...", "meta_tiktok": "..."},
  "window": {"from": 1791777600, "to": 1794200399, "defaulted": true},
  "late_sales": {"horizon_days": 30, "curve": "measured", "median_days": 2.1, "hours_adjusted": 61, "least_arrived": 0.42},
  "timezone": "America/New_York"
}
```

Each hour's rate is an empirical Bayes gamma-Poisson estimate: its own
conversions and exposure (cost, clicks or click-throughs) pulled toward what
its hour of the day and its day of the week do, as far as its traffic is
thin and as far as the window shows hours, days and single hours to differ
(`prior_strength` gives each pattern's weight, in conversions, for a typical
hour; the weight is mixed over what the window's spread allows rather than
fixed at one guess). For `roas` and `epc` the estimate counts revenue in
units of the average order, widened by how much order values vary, so one
large order is not read as a pattern. `estimate_low` and `estimate_high`
are the 10th and 90th percentiles: in seeded simulations of thin (under a
sale an hour) and thick grids they held the true figure 78% to 91% of the
time. `chance_worse` is the chance, in percent, that its true figure misses
the target, `chance_better` that it beats the average; `verdict` is `losing`
at 80 or more, `winning` at 20 or less and `unsure` between.

A sale is counted in the hour of its click, so recent hours have sales still
to come. Each hour's exposure is counted at `share_arrived`, the share of
its sales estimated to be in already: the delay from click to sale is
measured as `GET /reports/late-sales` measures it (the clicks of the 90 days
before the last 30, with the same filters, leaning on every traffic source's
delay and then on a preset when few sales were measured; `late_sales.curve`
says which), and each of the hour's clicks from the last 30 days is counted
at the curve's value for its age. Without this the last days read as worse
than they are, and their bids go down for sales on their way. When no delay
has been measured on the account (`late_sales.curve: "preset"`), nothing is
adjusted, since a preset delay would credit an account whose sales come at
once with sales that never come; the last days are then read as recorded.
A click is still one sale at most.

An hour with no exposure in the window (no cost for `cpa` and `roas`, no
click-throughs for `conv_rate`, no clicks for `epc`) is not judged: its
`verdict` is `no_traffic` when it had no clicks and `not_judged` when it
had clicks (free traffic, say), `chance_worse` and `chance_better` are
null, `bid_adjust` is null unless the hour is run with the blocks either side
(below), and its conversions do not count toward any other
hour's estimate, since a sale that cost nothing would make its hour and day
look cheap. The schedule marks such hours `not_judged` and leaves them out of
every paste, so pasting it never turns on an hour nothing was spent in;
`summary.hours_not_judged` counts them.

`bid_adjust` is in percent, rounded to 5: a bid moves only where the hour
is 9 in 10 likely to be at least 10% better than the average (a raise) or
10% worse (a cut), and by as much as its estimate leans from the average; in
seeded simulations a week where every hour truly sells alike moved under one
hour in 168. Any increase uses a five-point step at or below
`max_increase`, including after schedule blocks are merged. Changes under
10% are left at 0. `off` switches an hour off at 90% sure and twice as bad
as the target. Each day is then merged into at most six running blocks, the
most Google Ads takes, so an hour carries its block's setting, the
spend-weighted lean of its hours: an hour that alone would not move can take
its block's (in simulations about 7% of the spend in moved blocks was in
hours that truly leaned the other way). Only when a day cannot be brought to six
otherwise is a stretch of hours not judged run with the blocks either side
of it, at their setting. `lost` is the cost beyond what the hour's
sales were worth at the target, for `cpa` and `roas` only.

`paste` holds the schedule as text: Google Ads' ad schedule rows (hours
left out do not run), Microsoft Advertising's bulk rows, and the hours to
run for Meta and TikTok, which take no bid adjustments. Nothing is changed
on any platform.

A schedule is the whole week, and an hour it leaves out does not run. An
hour with no exposure inside the window is evidence the campaign does not
run then; an hour the window never reached is none (Monday and Tuesday say
nothing about Wednesday). The window is counted from its start to
its end or now; but when its first click with exposure comes after its start
and the same clicks had none in the 7 days before it (a campaign that began
inside the window), from that click instead; and when the clicks with
exposure end before the window does, with none after the window and some in
the same hours a week earlier (a campaign that stopped inside it, rather than
one whose nights are off), only to its last such click. When that does not reach every
hour of the week (every hour of the day with `same_every_day`), the hours are
still judged but `schedule` and `paste` are null and `not_scheduled_reason`
names the hours it missed and why. An hour counts as reached when a real
instant of it is in the window, so the hour a spring-forward change skips
needs another week's: a week of window reaches every hour, two across a
spring-forward change. A window that cannot be judged (no cost for `cpa` or
`roas`, no conversions, no revenue for `roas` or `epc`) answers every hour's
figures with the judging fields null, `fitted: false` and a
`not_fitted_reason`. The route needs `access_to_campaign_data`; servers that
serve it list `features.report_hour_by_day` in `/capabilities` (1.9.80 and
later).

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
`id` and `name` null (the page's "[No keyword]" row; its "[Not converted]"
row at a `goal`, `match_method` or `transaction` level), listed last. Children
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

## Channel mix

`GET /reports/channel-mix?margin=40` fits a weekly channel-mix model to the
account's own complete weeks (Monday to Sunday, in its timezone) before this
one, the last 104 unless `weeks` (20 to 156) says otherwise. Each week's total
sales are modelled as base demand, a trend, a yearly season (from 52 weeks)
and each traffic source's spend, carried over into later weeks and levelling
off as it grows, with a return that is never below zero; the fit is ridge
regression, its strength chosen by generalised cross-validation that counts
the carry-over and levelling-off it fitted. Each `low` to `high` is an 80%
range from a block wild bootstrap: the fit's residuals are flipped in sign a
run of weeks at a time (2 to 13 weeks, as long as the weeks' own
autocorrelation needs), so weeks that miss together stay together. On
simulated weeks with autocorrelated noise and a known answer (a seeded test
holds it), the range held the true return about 8 times in 10, and missed
above it about as often as below.

The last weeks whose sales are not 95% in yet are left out of the fit
(`weeks.held_back`) and a note says so: a week's arrived share is read from
the account's own delay from click to sale over the 120 days before the last
60, as `GET /reports/late-sales` measures it, leaning on a 7-day curve while
few sales have been measured. A week still collecting its sales would
otherwise read as a weak week for whatever spent in it. Each source's
`weekly_spend` still reads those weeks.

A week's spend is its clicks' cost by traffic source, and its sales the
revenue (or, with `sales=conversions` or no nonzero click revenue, the
conversions) on that week's clicks, as `GET /reports/timeseries` with
`interval=week` and `group_by=ppc_network` answers them under the same
filters. So a source's `tracked_sales` is what its own clicks are credited
with, and its `contribution` is what its spend adds to the total through
whichever clicks: the gap between the two is what last-click credit misses.
If click revenue is present but the exact net total is zero or negative, the report
keeps the signed total and returns `unfitted` without a budget plan.
When the selected clicks' revenue cannot be reconciled to the account
currency, the report returns `unfitted` with a null revenue total and
no plan. `sales=conversions` remains available.

```json
{
  "data": {
    "state": "modelled", "reason": null,
    "sales": {"measure": "revenue", "total": 1775305.28, "from_media": 1147178.66, "base": 628126.62, "media_share": 0.6462},
    "weeks": {"asked": 104, "used": 104, "held_back": 0, "from": "2024-12-02", "to": "2026-11-29"},
    "margin": 0.5, "break_even": 2,
    "channels": [
      {"ppc_network_id": 3, "name": "Google Ads", "kind": "source", "spend": 315366.69, "weekly_spend": 4752.65,
       "average_weekly_spend": 3032.37,
       "tracked_sales": 543028.98, "tracked_share": 0.3059,
       "contribution": {"low": 794248.81, "mid": 954291.9, "high": 1068901.54}, "estimated_share": 0.5375,
       "return": {"low": 2.5185, "mid": 3.026, "high": 3.3894}, "next_return": {"low": 2.0105, "mid": 2.1942, "high": 2.3418},
       "half_life_weeks": 0.6, "saturation": "some", "clear": true, "verdict": "pays_back",
       "demand": {"checked": true, "follows_sales": false, "follows_sales_t": 0.42, "moves_with_sales": 0.31},
       "evidence": "observational",
       "suggested_weekly_spend": 5099.26, "...": "..."},
      {"ppc_network_id": 5, "name": "Meta", "verdict": "below_break_even", "suggested_weekly_spend": 1964.12, "...": "..."}
    ],
    "plan": {"kind": "move", "from": {"name": "Meta", "ppc_network_id": 5, "kind": "source"},
             "to": {"name": "Google Ads", "ppc_network_id": 3, "kind": "source"}, "weekly_amount": 346.61, "ranking": {"...": "..."}},
    "fit": {"r2": 0.8967, "holdout_error": 0.0341, "holdout_weeks": 8, "seasonal": true, "reruns": 300},
    "warnings": [],
    "notes": ["Sales are counted in the week of the click that led to them, and only the sales Prosper202 tracked are counted."],
    "weekly": [{"week": "2024-W49", "start": "2024-12-02", "sales": 10769.93, "fitted": 13250.46, "base": 4424.35, "media": 8826.11}, "..."],
    "timezone": "America/New_York", "currency": "USD"
  },
  "other_currencies": []
}
```

- `return` is sales per $1 of spend on average, and `next_return` what the
  next 10% of spend returns at the spend of the weeks read. With `sales=conversions`,
  `cost_per_extra_sale` and `next_sale_cost` say the same as spend per
  conversion.
- `verdict`: `no_effect` when the model finds none, `unclear` when the range
  reaches zero or the source spent in under 8 weeks or under 2% of all spend
  (a `little_spend` warning names it), `clear` otherwise. With a `margin` and revenue,
  `break_even` is 1 / margin, and a clear source is `pays_back`,
  `below_break_even` or `near_break_even` by where its `return` range
  sits against it.
- `demand` asks whether a source's budget is set by demand, which a model of
  weeks cannot tell from an effect. `follows_sales_t` is the Newey-West t of
  last week's sales (trend and season taken out) in a regression of this
  week's spend on it, the source's own last two weeks and the other sources'
  spend; `follows_sales` when it is 2.5 or more in size, or 1.5 or more with
  `moves_with_sales` 0.6 or more (null, and `checked` false, with too few
  weeks). `moves_with_sales` is the correlation of spend and sales once trend
  and season are out. A source that follows sales reads `follows_demand`; one
  that moves with them (0.7 or more) reads `moves_with_sales` where it would
  otherwise read as an effect. Neither is given budget, and one that follows
  sales is not cut either; `below_break_even` stands, since demand can only
  have raised its return. A source whose spend rises in the same week as
  demand cannot be told from one that drives it, so a genuinely large source
  can read `moves_with_sales` too: pausing it in some weeks or places
  measures it.
- `evidence` is `observational` for every source (read from how sales moved
  with spend, not from a test), and `correlational` where its spend follows
  or moves with sales.
- `weekly_spend` is a source's spend a week now: the median of its last 4
  weeks, and 0 when it spent nothing last week. `average_weekly_spend` is its
  spend over all the weeks read, per week.
- `plan`: with a margin, `move` from a source whose next $1 clearly falls short
  of break-even to one whose next $1 clearly clears it, or `cut` or `grow` when
  only one side holds. Without a margin, `move` only when 8 of 10 reruns rank
  two sources' next $1 the same way and the better is at least 1.25 times the
  other. Otherwise `none`. Money leaves only a source that spends a week now,
  and goes only to one that spends a week now, spent in at least 8 weeks and at
  least 2% of all spend, has a return clearly above zero, and whose spend
  neither follows nor moves with sales (`may_receive_budget`, which is eligibility, not advice); `plan.ranking` compares those sources. A cut
  or a growth is 15% of the source's `weekly_spend`, and a move 15% of the
  smaller of the two. `suggested_weekly_spend` is each source's `weekly_spend`
  after the move.
- `warnings` say what limits trust: few weeks, under a year (season and spend
  can't be told apart), many sources for the weeks, a source that spent too
  little to measure, two sources whose spend
  moves together, spend that barely changes, a low fit, spend that follows
  last week's sales (`follows_demand`), or spend that moves with sales week by
  week (`tracks_sales`), whatever the season.
- `other_currencies` (beside `data`) lists the weeks' revenue recorded in
  other currencies than the account's. The sales the model reads leave them
  out, since nothing converts them; Overview › Channel Mix and
  `p202 report channel-mix` say so above and under their figures.
- At most 12 sources are told apart: past that the largest 11 by spend are
  kept and the rest modelled as one (`kind: "other"`, `ppc_network_id: null`).
  Clicks with no traffic source are a source of their own (`kind: "none"`)
  when they have spend; sources with sales but no spend count toward the base.
- `state` other than `modelled` (`no_clicks`, `no_spend`, `no_sales`,
  `too_few_weeks` under 20 weeks from the first with clicks, `too_few_sales`
  under one conversion a week on average, `unfitted` when no fit can be made or
  the fit credits the spend with more sales than there were) comes
  with a `reason`, and the model's fields empty or null.

It takes the report filters but no window and no `ppc_network_id` (each is a
`422` naming it): it reads every traffic source. Nothing is read from an ad
platform, and the answer holds totals only, no customer records. It asks for
`access_to_campaign_data` (a `403` without it) and reports scope. Servers that
serve it list `features.report_channel_mix` in `/capabilities` (1.9.80 and
later). A mix model shows what moved with sales over time; pausing a source in
some places and comparing is how to prove it caused them.

## Sales from visitors who refused

`GET /reports/refused-sales?period=last30` counts the sales your pixels
reported for visitors who refused tracking (a no in a consent notice, Global
Privacy Control, the opt-out page or `p202_consent=0`). Such a pixel is matched
to no click, by cookie or by address, so its sale is in no other report. It
adds one to its campaign's and day's count here, with its amount.

```json
{
  "data": [
    {"day": "2026-12-24", "aff_campaign_id": 12, "aff_campaign_name": "Offer A", "currency": "USD", "sales": 3, "without_amount": 0, "amount": 120.0}
  ],
  "totals": [{"currency": "USD", "sales": 14, "without_amount": 0, "amount": 620.0}],
  "window": {"from_day": "2026-11-24", "to_day": "2026-12-24", "timezone": "America/New_York"},
  "truncated": false
}
```

- **What is kept** is the row above and nothing else: no click, cookie,
  address, order number or time of day. So a repeat cannot be told from a new
  sale, and a visitor who reloads the thank-you page is counted again.
- **Which campaign** is the one the pixel names (`cid`, or `acip` on the older
  pixel). `aff_campaign_id` is `null` when a pixel names none on an install
  with one account; with several accounts such a sale is not counted, as
  nothing says whose it is. The Inbound Log says so.
- **The amount** is the pixel's `amount`, else the campaign's payout. A sale
  with neither is counted in `without_amount`. An event (`event=`) counts when
  it reaches, by itself, a goal the campaign pays for; a goal that needs an
  earlier event is not reached, because the earlier one is not looked for.
- **What is not counted:** refunds, postbacks and pixels that name the click
  themselves (those record the conversion on that click, marked
  `consent_withheld`), `p202.track()` events, and a visitor who refused on
  another site whose pixel does not say so.
- **Do not add these to an ad's results.** Nothing says which ad, if any,
  brought the visitor.

It takes the window (`time_from`, `time_to`, `period`; all time without one),
`aff_campaign_id` and `limit` (1 to 5000 rows, 500 by default, newest first;
`truncated` says when there are more, and `totals` always covers the whole
window). Sales are counted by the account's days, so a window that starts or
ends inside a day takes all of it. Any other parameter is a `422` naming it. It
asks for `access_to_campaign_data` (a `403` without it) and reports scope.
Servers that serve it list `features.report_refused_sales` in `/capabilities`
(1.9.80 and later).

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
`/capabilities` (1.9.80 and later).

## How sure each location's results are

`GET /reports/geo` judges each country, region or city with cost or a sale in
the window against a target, and says how sure the answer is. A location's
own cost per sale is shrunk by how much it has seen (empirical-Bayes
gamma-Poisson: the prior's strength, `model.prior_sales`, is fitted to the
account's own locations), so ten sales in Ireland count for less than two
hundred in the United States. A country is shrunk toward the account's
figure; a region or city toward its own country's (`model.shrunk_toward`),
with the location's own sales left out of its country's, so Indian cities
are not read against an average the United States pulls down.
Sales vary from day to day more than a steady rate would have them, so
`model.dispersion` (1 or more) is read from the busiest locations' days (up
to 200 of them, in blocks of about 5 expected sales; `model.dispersion_blocks`
counts them), and every location's sales and cost count as that many times
fewer: a run of good days is not read as surer than it is.
The reported `model.account_roas` includes signed net income for the
locations with usable cost.

| Parameter | Default | |
| --------- | ------- | - |
| `level` | `country` | `country`, `region` or `city` |
| `metric` | `cpa` | `cpa` judges cost per sale; `roas` judges income per unit of cost |
| `target` | break-even, or the account's | The cost per sale or return to beat, a number above 0 |
| `max_increase` | `50` | The largest bid increase, in percent (10-300) |
| `compare` | none | `previous` also judges the window before (see below) |

It also takes the window and every report filter.

With no `target`, a location is judged against break-even where the sales
carry income: a cost per sale of the average sale value, a return of 1. A
location is worth more spend while it earns more than it costs, so in an
account earning twice what it spends one paying 35 for a sale worth 50 is
scaled, not pulled back toward the account's 20. Where the sales carry no
income, or it cannot be verified, the target is the account's own cost per
sale. `model.target_basis` says which (`break_even`, `account` or `set`).
Income is what was recorded, so where it is revenue rather than profit, set
a `target` that covers the margin.

Each row is a breakdown row (its sums are `/reports/breakdown`'s for the same
window and filters, spend-ledger cost included) plus a city's `region_id`
and `region_name` (null at the other levels: a city is stored by name and
country, so the click's region keeps Springfield, Illinois apart from
Springfield, Missouri, and its `location` names the region; a city's
clicks with no known region of its own country are one row with both null)
and:

- `class`: `scale` (at least 80% sure it beats the target by 5% or more),
  `pull` (at least 80% sure it misses by 5% or more), `exclude` (at least 90%
  sure it misses, with enough seen), `early` (too little seen to judge, or no
  cost recorded) or `keep`. Rows come in that order, costliest first within a
  class. 5% is half the smallest bid change, the edge from which that change
  is closer to right than none; it also keeps many locations that are in
  truth alike from being called by chance. So a `keep` can carry a
  `chance_beats_target` of 0.8 or more: likely ahead, by less than a bid
  change is worth.

Three floors keep a small or lucky figure from being called. Below 10 sales
in the account (`model.min_account_sales`) every location is `early`: the
account's own rate, which each location is shrunk toward, is itself unsure
by more than ±30%. The prior is worth at least 5 sales (`model.prior_sales`),
so, judged against the account's own cost per sale, a location with no sale
is not pulled back until it has spent about 1.7 times that cost, nor
excluded before 5 times (a lower target set by hand calls it sooner). Under `roas`
the chance and range also carry the doubt in the location's sale value,
taking one sale to stray from it as far as order values typically do (as
likely to be worth half or double), so a return is not read surer than its
sales show. A location's sale value is only its income over its sales, so
one with fewer than 10 sales is
never `scale` (where it would be, it is `early` with its chance, estimate
and range null, since they rest on that value): it is judged at the higher
of its own sale value and the
account's (a `pull` or `exclude` holds even if its sales are worth what they
seemed), and it counts in the account's average sale value at the others'
average, so one large sale does not move it.
- `bid_adjustment`: the change from the location's bid now (what its figures
  were bought at): 0.25 is +25%, -0.3 is -30%, rounded to 5 points; 0 for
  `keep`, `early` and `exclude`. It is (performance - 1) / performance, the
  change after which the next unit of spend there earns the target, since
  the clicks a higher bid adds cost more than those it has: a location 50%
  ahead gets +35% (a third, rounded), one at two thirds of the target -50%.
  An increase is at least 10% and capped at `max_increase`, a cut at least
  10% and at most 90%.
- `chance_beats_target`, `estimate`, `estimate_low` and `estimate_high` (the
  10th and 90th percentiles), `seen` (the location's own figure, null with no
  sale or no cost), `performance` (above 1 beats the target),
  `spend_not_earning` and `share_of_spend`.

A `keep` or `early` location that could be called carries a test budget,
each figure the location's total spend in the window, not the spend to add:

- `call_at`: the spend by which its pace so far likely calls it, and
  `call_toward`, which way (`scale` or `pull`). Most such locations are
  called by the time a quarter more than the spend to add is spent.
- `stop_at`: the spend, with no more sales, at which it would be pulled
  back. It is never late.

Both model the account's rate and its own target moving with that spend.
They are null for a called location, one with no cost, and one that would
need more than the account's own spend added.

`totals.move_to_scale` (null with no `scale` location) prices the money in
`pull` and `exclude`: its `spend`, the `sales` (and `income`) it bought, and
`likely_sales` (and under `roas` `likely_income`) with `_low` and `_high`
(10th and 90th percentile), what the same spend would likely have bought at
the `scale` locations' pooled pace. The likely figures count sales still to
come, so read them beside `sales` plus `sales_to_come` (and `income` plus
`income_to_come`).

`compare=previous` also judges the window before, stepped back as
`/reports/summary` steps it, against this window's target, so a class that
changed says the location moved, not the average. Each row adds
`previous_class` (null where the window before had nothing to judge), and
the answer adds `window` and `previous` (`time_from`, `time_to`, `judged`,
`not_judged_because` and its class totals in `classes`). A window before that
cannot be judged, even for a reason that would be a `422` on this one (`roas`
with no income, more than 5000 locations, a start before 1970), is
`judged: false` with the reason, and every `previous_class` is null.

A location with no cost recorded (or a cost below 0) says nothing about what
a sale costs there: it is `early`, with those figures null and no bid, and
it is left out of the account's cost per sale, return and target;
`totals.no_cost` counts its locations and sales. A location whose income is
below 0 (corrections larger than its sales) is judged under `roas` as
earning none, and its `seen` shows the negative return; under `cpa` its
income is not read.

`location` is the name an ad platform takes: a region or city carries its
country ("Ontario, Canada"). `exports` holds the classes as text to paste:
`google_ads` and `microsoft_ads` location bid adjustments (tab-separated,
with the header row each platform expects), `exclusions` one location a
line, and `budget_moves` for platforms without location bids such as Meta
and TikTok. A list with nothing in it is null. Google Ads and Microsoft
Advertising read an uploaded adjustment as the location's whole adjustment,
replacing the one it has, so where a location already has one, enter
(1 + now) x (1 + change) - 1: +20% now and +35% here is +62%.

A city whose clicks carry no region, in a country that has regions, is
`ambiguous: true`: the row holds every city of its name there, Springfield,
Illinois and Springfield, Missouri alike, so it is judged but left out of
every list. And a list goes into one traffic source account's campaigns, so
when the cost is more than one account's (`cost_basis.traffic_source_accounts`,
clicks with no account counting as one), every list is null and
`exports_withheld_because` says why: filter to one account
(`ppc_account_id`) for its lists.

```json
{"data": [{"id": 19, "name": "United States", "country_code": "US", "location": "United States",
  "total_cost": 4200, "total_leads": 210, "cpa": 20, "class": "scale", "bid_adjustment": 0.25,
  "chance_beats_target": 0.9986, "estimate": 20.0966, "estimate_low": 18.4627, "estimate_high": 21.9995}],
 "level": "country", "judged": true, "not_judged_because": null,
 "model": {"max_increase": 50, "metric": "cpa", "target": 24.885993, "target_set": false, "target_basis": "account",
   "prior_sales": 6.234011, "shrunk_toward": "account", "dispersion": 1.2, "dispersion_blocks": 40,
   "account_sales": 210, "min_account_sales": 10},
 "unplaced": {"locations": 0, "total_clicks": 0, "total_cost": 0, "total_leads": 0, "total_income": 0},
 "exports": {"google_ads": "Location\tBid adjustment\nUnited States\t+25%", "exclusions": "United Kingdom"},
 "exports_withheld_because": null}
```

A location with neither cost, a sale nor income is left out. Traffic GeoIP
could not place (no location recorded, an Unknown country, region or city, or a
region or city in no known country) cannot be targeted, so it is judged nowhere
and summed under `unplaced`, where `locations` counts every click with no
location row as one. An account with no sales or
no cost in the window is listed with `judged: false` and the reason in
`not_judged_because`; `metric=roas` with no income is a `422` on `metric`,
and more than 5000 locations a `422` on `level` (narrow the window or the
filters, or ask a coarser level), never a cut list.

The answer names every location's results, so it needs
`access_to_campaign_data` (a `403` otherwise) and is not masked. Servers that
serve it list `features.report_geo` in `/capabilities` (1.9.80 and later). In
the CLI: `p202 report geo`; in the Claude connector: `report_geo`; in the app:
Analyze › Geo Confidence.

For ROAS, each placed location's recorded income must reconcile to counted
ledger entries in the account currency. If it cannot, the report lists the
raw amounts as recorded and explains why model fields, classifications, bid
adjustments and exports are unavailable. CPA still uses costs and sale
counts, with `model.account_roas` and `model.average_sale_value` set to
`null` when ledger amounts cannot be verified, and the target is then the
account's own cost per sale, never break-even. The currency summary covers
the account's report window, while this check uses only the placed clicks.

### What the figures rest on

A location is judged on the sales it kept. A sale click that a counted
reversal took back to no income is a refund: each row and `unplaced` carry
`refunded_sales` and `kept_sales` beside `total_leads`, and only
`kept_sales` counts as a sale. Income is already net of the reversals.

Sales come in after the click, so the last 30 days' cost has not bought all
it will. The answer reads how long sales take from the 90 days before those
30 (each traffic source's own delay, leaning on the account's by 20 sales'
worth, and the account's on a days-long preset), and counts recent cost only
by the share whose sales have had time: each row's `arrived` (1 when none of
its cost is recent) and `sales_to_come`, the sales its rate says that cost
will still bring. A location bought yesterday is therefore not pulled back
for sales it cannot have yet. `late_sales` says which curve was used
(`curve_basis`: `measured`, `blended` or `preset`), on how many sales, and
the share in by day 1, 3, 7, 14 and 30 (`arrived_by`); `model.arrived` is the
account's share. A window where none of the cost has had time is not judged.
`totals.move_to_scale` adds `sales_to_come` (and under `roas`
`income_to_come`), what the pull and exclude spend will still bring where it
is.

`cost_basis` says how the cost was known, as shares of it: `ledger_share`
from the spend ledger; `flat_cpc_share` from traffic source accounts whose
clicks all carry one CPC (at least 10 priced clicks), a set price rather than
what was paid, listed in `flat_cpc_accounts` with the CPC; and
`on_sales_share` from accounts whose cost is recorded only on clicks with a
sale, listed in `on_sales_accounts`. When half the cost or more is recorded
only on sales, a location pays only when it sells and every cost per sale
reads alike, so the account is not judged and `not_judged_because` says so.

`placement` gives what decides where a visitor is placed: `geoip`, the
database clicks are placed with now (`state`, `built_on`, `age_days`,
`stale_after_days`, as `/system/health` says it, and a `warning` when it is
stale, missing or unreadable), and `proxy_warning`, set when visits arrive
through a proxy `P202_TRUSTED_PROXIES` does not list, which places those
visitors where the proxy is. The proxy's address is shown in Account ›
Settings, to administrators.

### Writing the calls to a Google Ads campaign

A Google Ads destination that is connected and has an account picked
(`documentation/features/destinations.md`) can take the calls itself. In the
app, Geo Confidence shows an *Apply to Google Ads* panel to a user with the
Setup section when some location is judged `scale`, `pull` or `exclude`:
choose a campaign, preview the changes, then press *Apply*. In the API,
`GET /destinations/{id}/google-ads/campaigns` lists the account's campaigns
and `POST /destinations/{id}/google-ads/geo-bids` previews (`?dry_run=1`)
and applies; in the CLI, `p202 destination campaigns <id>` and
`p202 destination geo-bids <id> --campaign <ID> --dry-run`, then the same
with `--plan`.
API keys covered by AI agent limits can preview these changes. A person
applies them from Geo Confidence.

- **What is written.** The percentage for a location judged `scale` or `pull`
  applies once to its effective current bid. A 30% reduction from a 1.10
  modifier writes 0.77. The starting modifier comes from the location, the
  nearest applicable containing target with a modifier, or the neutral
  value 1.00. Ambiguous starting bids and results outside Google's range
  of 0.10 to 10.00 are left alone. One judged `exclude` is excluded from
  the campaign. `keep` and `early` are left alone. Prosper202 matches
  locations by name and country. It verifies the hierarchy for both current
  criteria and proposed changes. A city with a known region must have a verified
  administrative ancestor of the same name. If multiple plausible cities remain,
  the report leaves that location alone.
- **What is never done.** Where the campaign shows is never widened: a bid is
  set only on a location the campaign targets or one inside a verified
  broader target (a state of a targeted country) and not inside a location it excludes, and an
  exclusion is never added for a location the campaign targets or one that
  holds, or could hold, a target (a targeted postal code names no city, so a
  city in its state is left alone even if the postal path names a county).
  A separate child exclusion is also skipped when a verified parent already
  excludes it. A campaign that also targets a radius or
  a location group takes no exclusions. A campaign that targets every
  location takes exclusions but no new bids. Smart Bidding campaigns (target
  CPA or ROAS, maximise conversions or conversion value), and any whose bid
  strategy Google does not name, take exclusions only. A destination that is
  switched off changes nothing. Only Search, Display and Shopping campaigns
  are changed, at most 1000 locations at once.
- **Preview, then apply what was shown.** Preview leaves Google Ads unchanged.
  It lists `changes` (each with the effective bid before and after), `left_alone` with
  the reasons, `warnings`, Google's own check of the changes (`google_check`:
  `accepted` true, false with Google's message, or null when Google could
  not be asked), and a `plan`. Apply with the selected destination and the
  same plan. If a starting
  bid, proposed change or campaign name or status differs from the preview, the answer
  is a `409` and nothing is written. Run another preview to obtain a new plan.
  A fixed `time_from` and `time_to` keep the report window from moving.
- **Apply once.** Prosper202 records the underlying click observations and their
  report-value revisions before contacting Google. The same observations cannot
  move the campaign's bids again through a different filter, narrower window,
  destination alias or geographic level. Distinct clicks with identical totals
  remain eligible. A location can receive a new recommendation when it has new
  or revised observations. Report rows resolving to the same Google location
  share the result. Conflicting actions for the same location are left alone.
  Narrow the report to at most 50,000 observations per plan. Concurrent requests
  for the same campaign get a `409` with `details.reason` `campaign_busy`.
- **One change, read back.** Prosper202 sends the operations together and lists
  what the campaign shows afterwards in `applied`. An updated criterion must
  retain its identity. Immediate and later read-back both check the approved
  location and its verified ancestors, including their IDs and types. A refusal
  before sending can be retried. A confirmed refusal is a `422` with Google's reason. An uncertain result is a `502` with
  `details.reason` `unconfirmed`. Preview again to check what Google shows.
  When the recorded targets are visible, the preview marks them already
  applied. While any target still cannot be verified, `verification_pending`
  is true and further campaign writes are held (`409` on apply with
  `details.reason` `pending_verification`). The earlier bids can stay visible
  while a request is in flight. If the hold persists, check the campaign
  in Google Ads and contact your Prosper202 administrator to investigate.
- **Which clicks.** Name the traffic source whose clicks Google sent with
  `ppc_account_id` or `ppc_network_id`. To use every traffic source, omit
  both source filters and set `all_traffic_sources: true`. A source that
  covers more than one traffic source account's cost is refused with a
  `422` on `report`, as the report withholds its own lists then
  (`exports_withheld_because`); with `all_traffic_sources` the pooled
  figures are written and `warnings` says so. A city the report marks
  `ambiguous` is left alone.

It needs both `access_to_setup_section` and `access_to_campaign_data`.
Servers that serve it list `features.google_ads_geo_bids` in
`/capabilities` (1.9.80 and later).

## Platform claims

`GET /reports/claims?claimed_conversions=3:480,5:260&period=last30` puts the
conversions each ad platform reports in its own ads manager beside what
Prosper202 counted for the traffic source that platform sends, over the same
window and filters. The caller types the claims; nothing is read from or sent
to any ad platform.

| Parameter | Description |
| --------- | ----------- |
| `claimed_conversions` | Required. `ID:NUMBER` pairs separated by commas: a traffic source id (from `GET /ppc-networks`), a colon, and a number of 0 or more with up to 4 decimals and no thousands separators. At most 20 sources, each once |
| `claimed_revenue` | The revenue each platform claims, in the same form, for sources in `claimed_conversions` only |
| `claimed_view_through` | The part of each claim the platform credits to ad views, in the same form, at most the source's claimed conversions |
| `click_only` | `1` takes each claim's view-through out, and the same share of its claimed revenue, before comparing; needs `claimed_view_through` for every claimed source, including 0 if it reports none |
| `counting` | How the platforms count: `every` (the default) counts each purchase, as ad platforms count purchases, so a click that bought twice is two and a refunded sale stays counted; `one` counts each click that bought once, for a platform set to count one conversion per click |

Every report window and filter applies except `ppc_network_id`, which is a
`422` (the claims name the sources, and the other sources are what they are
compared with). An id that is not one of the account's traffic sources is a
`422` naming it; a deleted source is accepted, since its clicks are still in
the window. The route asks for `access_to_campaign_data` (a `403` without
it).

```json
{"data": [{"ppc_network_id": 3, "name": "Facebook", "platform": "Meta",
  "platform_window": "7-day click, 1-day engage-through, 1-day view",
  "claimed_conversions": 480, "counted_conversions": 480, "tracked_conversions": 300,
  "extra_conversions": 180, "over_claim": 1.6, "likely_share": 366.55,
  "likely_share_low": 350, "likely_share_high": 366.55, "cpa_claimed": 12.5, "cpa_tracked": 20}],
 "totals": {"conversions": 1000, "claimed_sources_conversions": 550, "other_conversions": 450,
  "claimed": 740, "extra_conversions": 190, "over_claim": 1.3455, "verdict": "over"},
 "click_only": false, "currency": "USD"}
```

`over_claim` is the claim divided by the source's own conversions (null when
it had none). Under `counting=every` a source's conversions are its counted
ledger sales that are not reversals, plus one for each click that converted
before the ledger and has had no conversion since; under `one` they are the
clicks that converted. Claimed revenue is compared with the revenue before
refunds (`tracked_revenue_before_refunds`, with `refunded` the part refunds
took back), since a platform keeps a sale it credited when the sale is
refunded; `tracked_revenue`, CPA and ROAS on Prosper202's side are after
refunds. The answer names the `counting` it used. `likely_share` is what the claims alone suggest each platform
drove if the sales two platforms both claim were split evenly over the sources
claimed; `likely_share_low` and `likely_share_high` bound it (the claims
overlapping fully nested, or spread out). A source whose own count is far
below its likely share may be missing conversions in Prosper202.
`totals.verdict` is `over` when the claims run more than 3% past the claimed
sources' conversions, `under` when more than 3% below, `matches` within it,
and null when there were no conversions at all. A claim against claimed
sources that counted none, while other sources did, is `over` (with
`over_claim` null: there is nothing to divide by). The rows also carry the claimed,
counted and tracked revenue, `revenue_over_claim`, `cost`, ROAS on the claims
and on Prosper202's revenue, and `view_share`. Servers that serve it list
`features.report_claims` in `/capabilities` (1.9.80 and later).
## Ad fatigue

`GET /reports/fatigue` is Analyze › Ad Fatigue: each ad's rate over its last
28 days, against its launch and against every other ad, on the install's own
data. Nothing is changed on any platform, and no model outside the install is
asked.

Each day counts half as much as the day a week after it, so the trend is the
ad's recent one and a long run still steadies it. How far real days scatter,
and how far a good or bad day carries into the next, are measured over the
account's ads and widen each range to match.

An ad is judged on its own wear: its rate's trend once two things every ad
shares are taken out. The first is the days: the account's weekday cycle,
read over every ad's days in the window when two or more ads ran, and each
day's swing all the ads made beyond it (a holiday, an auction, a slow day). The second is the slope
the account's ads share, read so that a few ads wearing at once in a steady
account are not taken for the whole account sliding. The trend is averaged
over the shapes wear takes (a steady fall, a fall that starts partway, a
fall that slows). `change_per_week`, its range and `chance_falling` are that
own trend; `crosses_target` follows the whole rate, which the cost per sale
follows.

An ad is `wearing` when it is 97% sure to be falling at least 7% a week on
its own on today's read and on yesterday's (the same model on the days up to
the day before the ad's newest one, so an ad with no traffic on the last day
is not confirmed by the same days read twice), so one uneven day does not
flag it; `worn` when it is also
95% sure to be falling and is 30% below its launch rate or over the target.
An ad whose rate stepped down and stayed down is `worn` too, and `why` gives
the step's size and first day: the window split into two flat levels (each
at least 3 days) where they fit best, the later one 95% sure to be at most
half the earlier one and at most half the launch rate. The rate after a step
is flat, so the trend alone reads no fall and would leave it `holding`. The
days after the step are the days read, so for a click dimension it needs 3
days whose sales are in (`sales_settled_through`). One whose last 7 days read
are 95% sure to be at most half its first 3 days (a fall before the window,
or one no single step describes) is `worn` too, and `why` says how far. Both
are read on the ad's own rate, with the account's slope (as for the trend)
taken out over the 28-day window it is read on, and for a step the days
every ad shared as well, so an account sliding as a whole does not make each
of its ads `worn`; the sizes in `why` are the ad's own. With only one ad
fitted, the account's slope is that ad's own, so none is taken out. The slope is not
carried back to a launch before the window: the account is not measured
there, so how it moved before the window stays in the fall from launch.
An ad surely past the target (`crosses_target.in_days` 0, and even the high end
of its last 7 days' sales, 95%, would cost more than the target) that is
neither worn nor wearing is `over_target` and says so in `why`: it costs too
much rather than wearing out. Past the target but not surely, it stays
`holding` and `why` says so. One past the target whose rate falls only as the account's does
stays `holding` with `falling_with_account`, says "past the target" in
`why`, and is left out of the plan, since a new ad may fall the same way.
Worn, `over_target` and wearing ads get `new_ad_live_by`, worn and
`over_target` ones the day after the data's last day.
An ad falling on its own on today's read only stays `holding` and says so in
`why` until a second day confirms it. One whose whole rate is falling (90%
sure, at least 5% a week) while the account's ads are falling too, and not
on its own, is `holding` with `falling_with_account: true` and says so in
`why`: the season or the audience is the likelier cause, and a new ad may
fall the same way. `all_falling` says most judged ads (60%) are falling and
the account is too. Beside these, `vs_account_per_week` is an ad's change
beside the other judged ads' on the same days and
`chance_faster_than_account` the odds it falls faster (at least 3 judged
ads).

The hours of the day an ad shows at are read too, so a move to hours that
click or sell less is not read as wear. The account's rate by hour (in its
own time zone, drawn toward its average where an hour has little traffic)
gives each of an ad's days the rate its hours predict, and the trend reads
each day against the hours it shows at now; `rate_now` is its rate at those
hours. `hour_mix_change` is how much better or worse its hours now do than
in its first 7 days read (-0.3: hours that do 30% worse), and a holding ad
whose hours do 10% worse or more says so in `why`. It is null when the ad's
days were read without their hours: `by=ad` reads the hours of the ad days
the ledger holds by the hour, and an ad with a day sent as one row is read
by its days alone. The click dimensions read each click's hour, with sales
per click by hour taken from the days whose sales are all in. A change of
placement or audience within the same hours is not taken out.

- `by=ad` reads the spend ledger: impressions, the platform's clicks and
  spend per ad and day, in the account's currency (rows in another currency
  are counted in `other_currency_rows`, not read). The rate is clicks per
  impression. Sales are those of clicks tied to the ad by their ad set and
  traffic source (send `ad_id={ad_id}` on the tracking link; `sales_tied`
  says whether any were). An ad no click is tied to has `sales`,
  `cost_per_sale_now` and `crosses_target` null and is left out of the
  average cost per sale and the default target (`ads_without_sales` counts
  them). The clicks are all in on their day and the trend reads every day;
  the sales of the newest days are still arriving, so each ad's sales per
  click, cost per sale and the default target stop at
  `sales_settled_through`, as below. It takes the window and `show`, and
  refuses any other filter by name.
- `by=utm_content`, `c1` to `c4` or `text_ad` names an ad by what the click
  carried. The rate is sales per click, and cost comes from the clicks or the
  spend ledger, as the other reports read it. Every report filter applies.
  A sale sits on its click's day and arrives later, so each ad's trend,
  7-day figures and sale rate stop at `sales_settled_through`: the last day
  whose end plus the time nine in ten of the account's sales took to arrive
  (`sales_lag_hours`, two days when fewer than 20 sales measure it, a week at
  most) has passed. `sales_settled_note` says when days were left out.
- Without `by`: `ad` when the ledger has impressions in the window and no
  click filter is given, else `utm_content` (`by_is_default`).

Each row has a `status` (`worn`, `over_target`, `wearing`, `holding`, `rising`, `thin`
when there is too little to judge, `off` when it stopped more than two days
before the data's last day), `change_per_week` with its range and
`chance_falling`, `crosses_target` (in how many days, and on which day, its
cost per sale crosses `target`; `in_days` is `null` beyond 90 days) and
`new_ad_live_by` (`lead` days before; default 5, at most 60). `target` is a
cost per sale in the account's currency (`target_basis: yours` when sent).
Without one it is what a sale brings in, the account's revenue per sale
over the days whose sales are in (`revenue_per_sale`; past it an ad loses
money; `target_basis: break_even`), or with no revenue recorded the average
cost per sale plus 20% (`above_average`); both are `target_is_auto: true`.
If observed net revenue is zero or negative, the report keeps signed
`revenue_per_sale` where there are sales and leaves `target` unset
(`target_basis: nonpositive_revenue`). If the revenue currency cannot be
verified against the spend currency, revenue per sale and the automatic
target are withheld (`target_basis: unverified_currency`). Scheduling in
these cases uses the observed rate trend. With no cost read at all there is no cost per sale, `target` and
`target_basis` are `null`.
`summary.wear_cost_7d` is the last 7 days' spend on tired ads times how far
their rate fell from launch. For an ad that ran before the range
(`launched_in_window: false`), "launch" is its first 3 days in the range, so
`rate_at_launch` and `drop_since_launch` move with the range.
An ad whose days no trend describes is `thin` with its reason (`why`): one
day holding most of its events at five times the rest's rate, or a rate
fitted as climbing more than tenfold. On simulated accounts (7,496 ads, a
set kept aside until the model was final) about 95 in 100 ads clearly
wearing on their own (10% a week or more) were flagged, 94 in 100 flagged ads were wearing, and 2 in 100
steady ads were flagged. With the fewest days and events judged (5 days,
about 30 events) the odds are wider: read `chance_falling` beside the
status.

The window is the 30 days before today unless `period` or `time_from` says
otherwise, and ends with yesterday: today is left out while its sales come in
(`today_left_out: true` when the window reached today), and a window that
starts today is a `422` naming `period` or `time_from`. At most 500 ads, and
at most 20,000 ad-days (an ad on a day), are read, the most exposed first
(`truncated`; `ads_read` says how many, fewer over a long window). Servers
that serve it list `features.report_fatigue` in `/capabilities` (1.9.80 and
later).

### What the account's own history teaches it

For `by=ad` the report reads with what the account's spend ledger taught
it, in `learning`. Once a week the hourly cron replays the model over each
of up to 180 past days of every account with impressions in the last 30
days, reading each day as the report read it then; `POST
/reports/fatigue/learn` (and `p202 report fatigue --learn`) does it now.
It needs `access_to_update_section` as well as `access_to_campaign_data`,
since it changes what the report reads with, and one learning per account
runs at a time: while one runs (from the API or the cron), a second is
answered `409` with `details.job` `fatigue_learning`, the lock it holds
and the database connection holding it.

Each day's read of an ad is graded by what the ad's own clicks then did:
its clicks per impression over the 14 days after the day against the 14
up to it, with the short swings every ad shared taken out (each other
ad's daily rate against its own centred 15-day level, the ad itself left
out), tested exactly (binomial, with the counts scaled down by how much
more the account's days vary than counting explains). The ad **fell**
when the ratio is below 0.93 with 97.5% confidence, was **steady** when it
is above 0.93 with 95% confidence, and otherwise there was too little to
say: such a day, and a day with too few other ads to read the shared
swings from, is counted (`history.ad_days_unclear`) and graded as
neither. Wear every ad shares is still wear: it is not taken out, since
only swings shorter than the level's 15 days are. An ad the ledger knows
by the hour on every day it showed is read as the report reads it: each
day's impressions are weighted by the rate its hours predict, in the
labels, the noise they are scaled by and the weekday cycle, so a move to
hours that click less is not wear, and the replay reads each day with its
hours. The account's rate by hour is read once, over the whole learned
period, not over the 30 days before each replayed day. The same labels
grade the bar, the prior and the ranges.

Against the simulation's own truth (ten kinds of account, below), the
share of labels that were wrong:

| Kind | Labelled against the account's other ads (earlier): fell / steady | Against ads launched in the last 7 days: fell / steady | These labels: fell / steady |
|---|---|---|---|
| all | 4.6% / 9.4% | 16.6% / 13.0% | 0.9% / 0.6% |
| baseline | 2.8% / 5.6% | 10.8% / 12.2% | 0.2% / 0.9% |
| fast wear | 1.4% / 4.5% | 5.9% / 15.0% | 0.0% / 0.6% |
| slow wear | 16.4% / 9.6% | 40.5% / 16.0% | 3.2% / 1.0% |
| wear by exposure | 7.2% / 18.4% | 10.1% / 14.7% | 0.0% / 0.4% |
| weekday cycle | 4.3% / 11.0% | 23.1% / 12.7% | 0.0% / 0.6% |
| holidays | 2.4% / 10.0% | 11.4% / 14.7% | 0.5% / 0.3% |
| few ads | 6.6% / 13.7% | 10.7% / 10.6% | 0.4% / 0.4% |
| account-wide slides | 4.8% / 13.2% | 12.3% / 13.0% | 4.2% / 1.0% |
| noisy days | 5.1% / 11.1% | 24.8% / 17.2% | 1.0% / 1.1% |
| mostly steady | 12.8% / 1.0% | 46.4% / 3.9% | 0.1% / 0.3% |

Ads launched in the last 7 days are no control in these accounts, since
an ad wears from its first day. The price of these labels is that about
three in five ad-days are unclear, against two in five before.

- **The bar.** Nine bars, from strictest to loosest, are tested in turn
  on the account's steady ads in 28-day units, stopping at the first that
  fails: a bar holds when its false alarms are at most 5% with 90%
  confidence (an exact binomial bound, so 45 clean units at the least).
  The loosest that holds is used only when, paired unit by unit with the
  model's own bar on the same days, none of wearing ads flagged within a
  week, steady ads flagged and flags that were wearing is worse by more
  than one paired standard error and at least one is better by more than
  two; otherwise the model's own bar (97% sure, 7% a week) stands.
  `learning.bar` says which, with the bound.
- **The prior.** The account's dispersion, the spread of its ads' trends
  and its weekday cycle are estimated from the replay and pooled with the
  latest learning of every other active, undeleted account on the
  install (up to 200; another account's stored learning that cannot be
  read is left out and logged with its account and field):
  each is drawn toward the install's value by its own error beside the
  spread between accounts (credibility weighting, the spread estimated
  by DerSimonian and Laird), or, with no other account, toward the
  model's own by how much history there is. It is used only when the
  same paired test accepts it (`learning.prior.used`,
  `accounts_pooled`).
- **Crossing ranges.** The replay's forecasts of when an ad's cost per
  sale crosses the target are graded by when it did (its clicks per
  impression over the 14 days around a day reaching the rate at which the
  cost per sale meets the target). With at least 30 of its own forecasts
  checked against the range the forecasts before them gave, and within 5
  points of 80% inside, the account's own split conformal range is shown
  (`learning.warnings.calibrated`, `crosses_target.learned`). Where more
  than a fifth of past forecasts never came true, only the earlier end is
  set and the later is open. Otherwise no learned range is shown: every
  past forecast is still graded and kept in the account's record
  (`learning.warnings.graded`, `model_range_covered`), and the model's own
  range is read as before. The install's accounts' forecasts are also
  checked together (each account's against the range the others gave)
  and the check is kept with the learning, but it gives no range: on the
  sealed holdout below, a range from it held 75% of crossings where 80%
  was claimed.

`learning.record` is the replay's track record with what was learned and
`learning.default_record` the model's own on the same days, each rate with
its 90% range. `learning.status` is `not_learned` until the first learning
and `not_applicable` for a click dimension, which is read as before.

Measured on simulated accounts of ten kinds (a baseline, fast and slow
wear, wear driven by exposure, a weekday cycle, holidays, few ads,
account-wide slides of a few weeks, noisy days, mostly steady ads): 320
accounts, 32 of each, dealt into installs of 8, from seeds written down
and hashed before anything ran on them, with the learner and the model
frozen and hashed before it ran; each graded against the simulation's own
truth over the 56 days after the history it learned from. The intervals
are 95%, from 2000 bootstrap resamples of accounts within each kind, the
differences paired account by account. The simulated accounts carry no
hours, so reading an ad by its hours is held by the tests, not by this
measurement.

| History learned from | Wearing ads flagged within 7 days (of 1116) | Flags that were wearing (of 1584) | Steady ads flagged (of 2161) |
|---|---|---|---|
| none (the model's own) | 57.4% [54.3, 60.5] | 90.2% [88.6, 91.8] | 2.8% [2.2, 3.4] |
| 30 days | +0.0 [+0.0, +0.0] | +0.0 [+0.0, +0.0] | +0.0 [+0.0, +0.0] |
| 60 days | +0.0 [+0.0, +0.0] | +0.0 [+0.0, +0.0] | +0.0 [+0.0, +0.0] |
| 120 days | +0.0 [+0.0, +0.0] | +0.0 [+0.0, +0.0] | +0.0 [+0.0, +0.0] |
| 180 days | +0.0 [+0.0, +0.0] | +0.0 [+0.0, +0.0] | +0.0 [+0.0, +0.0] |

The three count differently from the model's figures above. Here a
wearing ad is one whose own rate first falls 10% a week or more inside the
56 days, after 7 days of running and with 7 more to run, and it counts as
caught only when flagged within the 7 days that follow; read over the 56
days, 79.3% [76.9, 81.5] of the 1374 ads whose own rate fell 10% a week
or more were flagged on some day. A flag is right when the ad's own rate
was falling 3.5% a week or more on its first day (91.5% at any fall). A
steady ad counts once if any of its daily reads over the 56 days flagged
it; on its last read alone, 0.2% of 2486 were. The kinds also differ:
noisy days, slow wear and few ads are read here, and the fall is graded on
the simulation's truth.

Learning was to stay on only if it was no worse than the model's own on
all three at 120 and 180 days and not worse at 30 and 60. It passed, and
stays on, but plainly because it changes nothing the three read: on the
sealed holdout no account's bar moved and no pooled prior passed its
test, so every flag and every warning is the model's own. What learning
does today is grade the model's past flags and crossing warnings on each
account's own days and keep that record (`learning.record`,
`learning.warnings`), and show an account's own range only where its own
30 checked forecasts held 80% within 5 points (one account in 320, at 180
days).

The install's pooled range is not shown. It was measured on the same
holdout, at the accounts its check on the install's past forecasts would
have shown it to:

| History learned from | Accounts it would be shown to | Its check on the install's past forecasts | Crossings inside it, at read | The model's own 80% range, at read |
|---|---|---|---|---|
| 30 days | 0 | 98 of 119 (82.4%) | none | 33.2% of 735 |
| 60 days | 24 | 653 of 794 (82.2%) | 27 of 39 (69.2%) | 32.8% of 680 |
| 120 days | 280 | 1742 of 2144 (81.3%) | 312 of 415 (75.2%) | 34.8% of 89 |
| 180 days | 311 | 2932 of 3625 (80.9%) | 349 of 463 (75.4%) | 30.8% of 13 |

Called an 80% range, it held 75.4% of crossings at read at 180 days
(71.3 to 79.1 as a binomial interval, wider still since crossings of one
account move together), and its check on past forecasts (80.9%) did not
foresee that. By kind, at 180 days it held from 68% (fast wear, 54 of
80) to 90% (slow wear, 18 of 20): baseline 69%, wear by exposure 77%, few
ads 69% (11 of 16), holidays 75%, noisy days 89%, account-wide slides
77%, mostly steady ads 71% (12 of 17), weekday cycle 87%. It was open at
its later end in 38 of the 39 installs where it held. The check is still
made and kept with each learning, for the record; no page, API field or
CLI line presents it as a range. Learning an account takes about 5
seconds (at most 20) on 180 days, four learning at once on four cores.

## Target bids

`GET /reports/bids?aff_campaign_id=12&period=last30` works out what a new
customer of the campaign is worth over a horizon, and the cost per click,
per customer and per 1,000 views that keeps the profit you want. Analyze ›
Target Bids and `p202 report bids` show the same answer.

Every figure is filled in for you, and the answer's `inputs` says where
each came from:

| Source | Meaning |
| ------ | ------- |
| `override` | given in this request (`order_value=49`, `gross_margin_pct=70`, …) |
| `saved` | the campaign's economics (`GET`/`PATCH /campaigns/{id}/economics`) |
| `measured` | the campaign's own figures in the window (its conversion rate; the order value, before refunds when a refund rate is applied and after them when none is; the share of income refunded, a partial refund counted as its part), and from all of its customers, whatever the window (repeat orders, monthly churn over the last 90 days, and under the `subscription` model the average monthly price when enough subscriptions stand behind it); see [How the measured figures are read](#how-the-measured-figures-are-read) |
| `payout` | the campaign's payout when no sale amount was recorded in the window. An explicitly recorded zero is measured. |
| `default` | a stand-in, named in `assumptions` when it is something only you know (gross margin 100%, keep 30% of a customer's profit) |

Measured churn uses paid active and past-due subscriptions and paid
cancellations from active status in the past 90 days. A cancellation can count once service has
started. For older paid cancellations without a recorded prior status, the
cancellation counts from its effective date.
The measured monthly price requires at least 20 active subscriptions with
positive monthly recurring revenue in the account currency.

The orders model measures the first counted sale and its refunds per lead.
Later purchases on the same click still appear in the observed income totals
and contribute to the repeat-order evidence when linked to a customer.
Measured revenue and refund amounts require counted ledger entries in the
account currency that reconcile with the scoped click totals. When they
cannot be verified, the report can still use an order value you supply.
Changing the account currency clears saved order values and fixed costs per
customer. Other campaign economics are preserved.

The figures: `model` (`orders` or `subscription`), `order_value`,
`monthly_churn_pct`, `repeat_orders_per_year`, `horizon_months` (1 to 60),
`gross_margin_pct`, `payment_fees_pct`, `refund_rate_pct`,
`fixed_cost_per_customer`, `conv_rate_pct`, `close_rate_pct` and
`keep_profit_pct` (0 to 95). `current_cpc` is the cost per click paid now,
the window's average when not given. A figure the answer needs and finds
nowhere (an order value, a conversion rate) is listed in `problems`, and
`result` is `null`.

```json
{"data": {"aff_campaign_id": 1, "currency": "USD", "model": "subscription",
  "inputs": {"order_value": {"value": 49, "source": "saved"}, "monthly_churn_pct": {"value": 6, "source": "saved"}, "conv_rate_pct": {"value": 1.664936, "source": "measured"}, "…": {}},
  "platforms_source": "saved",
  "measured": {"clicks": 1000, "leads": 20, "conversion_rate": {"observed_pct": 2, "prior_pct": null, "prior_basis": "none", "posterior_mean_pct": 2.047952, "used_pct": 1.664936, "quantile_pct": 20, "sales_needed_for_verdict": 10}, "…": 0},
  "result": {"lifetime_profit": 329.791223, "target_cpa": 230.853856, "max_cpa": 329.791223, "target_cpc": 3.84357, "max_cpc": 5.490814, "payback_months_target": 6.255024, "discount_rate_pct": 10, "repeat_half_life_months": null, "…": 0},
  "current": {"cpc": 0.5, "source": "measured", "verdict": "under_target", "…": 0},
  "platforms": [{"name": "Search ads", "ctr_pct": 4, "converts_pct": 100, "target_cpc": 3.84357, "max_cpc": 5.490814, "target_cpm": 153.742784, "max_cpm": 219.632549}],
  "traffic_sources": [{"ppc_network_id": 1, "name": "Search ads", "clicks": 600, "leads": 18, "conv_rate_pct": 3, "conv_rate_used_pct": 2.245497, "avg_cpc": 0.7, "target_cpc": 5.183817, "max_cpc": 7.405452, "verdict": "under_target"}],
  "drivers": [{"input": "order_value", "label": "Price", "target_cpc_change_if_20pct_better": 0.768714, "target_cpc_change_if_20pct_worse": -0.768714}]}}
```

`platforms` turns the target into a cost per 1,000 views with the
click-through rate saved for each ad platform (`platforms_source` is
`saved`); no rate is assumed, so with none saved it is empty and
`platforms_source` is `none`. This route takes no list of its own: save one
to set them. `traffic_sources` prices each source's conversion rate,
shrunk toward the campaign's and taken at its 20th percentile
(`conv_rate_used_pct`), at the campaign's customer value. Both sets of bids
cap the estimated click-to-lead rate at 100% before applying the close rate.
`drivers` ranks the figures by how far a 20% change moves the target CPC. The route takes the reports' window and filters, needs
`access_to_campaign_data` and the `reports` read scope, and a campaign that
is not the account's is a `404`. Servers that serve it list
`features.report_bids` in `/capabilities` (1.9.80 and later).

### How the measured figures are read

- **Conversion rate.** The window's leads per click, as a Beta-binomial
  posterior shrunk toward the account's other campaigns over the same
  window: their pooled rate is the prior's mean once they have 10 sales,
  and how far their rates spread (read at its upper bound, so a few
  campaigns that agree by chance do not make the prior too strong) sets
  how many clicks it is worth. With no such campaigns the prior is
  Jeffreys' Beta(1/2, 1/2). The bids take the posterior's 20th percentile:
  the rate it is at least with 80% probability, so one sale in ten clicks
  does not bid as a 10% rate. In seeded simulations (tests/Bids) the true
  rate was at or above it 81% of the time. `measured.conversion_rate` gives
  the observed rate, the prior, the posterior mean and the rate used.
  Fewer than 10 leads behind it: `current.verdict` is `too_few_sales`, and
  `assumptions` says the bids are a careful first estimate. Each traffic
  source's rate is shrunk the same way toward the campaign's, and a source
  is called under or over its target only from 10 sales.
- **Order value and refunds.** A click's income is the sum of its sales net
  of their refunds, every order on the click included. Under the orders model
  the order value is the first counted sale per lead; under the subscription
  model, without enough subscriptions to price, it is the average payment,
  (income + refunded amount) / conversions, so a click's renewals are
  averaged rather than summed. Either is before refunds when a refund rate is
  applied, and the refund rate is the refunded share: refunds come off once,
  and repeat orders come in through `repeat_orders_per_year`, not added to
  the first order.
- **Monthly churn.** Cancellations in the last 90 days over the
  subscriber-months at risk in them, among the paid subscriptions described
  above (a subscription counts from when it started or the 90 days began, to
  when it was cancelled or now; a past-due one is still at risk), as a Gamma-Poisson posterior worth 24
  subscriber-months at the account's other campaigns' churn (5% when they
  have under 60 subscriber-months), taken at its 80th percentile. No
  cancellation yet is not 0%. `measured.churn` gives the prior, the
  posterior mean and the churn used.
- **The lifetime.** Revenue after the first sale is discounted at 10% a
  year (`result.discount_rate_pct`), the repeat-order rate halves every 12
  months (`result.repeat_half_life_months`, null for a subscription), and a
  refunded customer is counted as buying nothing after.

### A campaign's economics

`GET /campaigns/{id}/economics` is what you gave the campaign, each figure
`null` when not given, with `updated_at`. `PATCH` changes the
figures the body names and keeps the rest; `null` clears one, so the bids go
back to measured or default. `platforms` is a list of up to 10
`{"name", "ctr_pct", "converts_pct"}`, `converts_pct` being how well the
platform's clicks convert against the campaign's (100 is the same). A number
sent as text, a value out of range or an unknown key is a `422` naming it.
Both are Setup's: they need `access_to_setup_section` and the `campaigns`
scope.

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
    "budget": 60000, "budget_source": "asked", "last_month": {"month": "2026-11", "spend": 27310.4, "usable": true},
    "target_cpa": 27, "daily_budget": null,
    "platform": {"id": "meta", "label": "Meta", "note": "Meta's developer docs say an ad set can spend up to 25% more ..."},
    "tracked": true, "verdict": "under",
    "so_far": {"spend": 8264.52, "spend_expected": 8264.52, "spend_complete_through": "2026-12-09",
               "conversions": 337, "conversions_to_come": 21.4, "conversions_expected": 358.4,
               "revenue": null, "revenue_expected": null, "cpa": 23.06, "cpa_seen": 24.52,
               "unallocated": 0, "unallocated_included": true},
    "left_out": [{"date": "2026-11-27", "reason": "odd_day", "spend": 96.1}],
    "forecast": {"spend": {"low": 22646.13, "mid": 26528.85, "high": 30977.33},
                 "conversions": {"low": 905, "mid": 1065, "high": 1256},
                 "cpa": 24.91, "revenue": null, "roas": null, "chance_over_budget": 0,
                 "capped_share": 0, "day_cap": null, "month_cap": null},
    "pace": {"last_7_days": 994.83, "level": 887.85, "trend_per_day": -7.4, "day_to_day_spread": 0.27,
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
    "days": [{"date": "2026-12-01", "spend": 633.39, "spend_complete": true, "unallocated": 0, "conversions": 30,
              "conversions_to_come": 0.2, "sales_complete": true, "revenue": null}, "..."],
    "notes": ["1 day far off the days around it was left out of the pace (2026-11-27); its spend still counts in the month.",
              "About 21 more sales are expected on this month's clicks from the usual delay between click and sale; ..."],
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

- **Which days.** Where spend-ledger cost is in the days, the last day the
  ledger holds whole for every platform that wrote to it in the last 14 days
  is `so_far.spend_complete_through`; the days after it are still being
  imported and partly costed at click CPC, so they are forecast like the days
  left, with what they recorded as the least they come to, and listed in
  `left_out` as `spend_incomplete`. `so_far.spend_expected` is the month's
  spend with them at their expected spend. Without a report filter, ledger
  spend that no click carries the ad of is in the days and in
  `so_far.unallocated`; with one it belongs to no filtered view, so it is
  only named (`unallocated_included: false`). A platform with nothing newer
  than 14 days is taken to have stopped and named in a note.
- **Spend.** Each weekday's share of spend (`weekday_pattern`) comes from
  the days, a day with no clicks counting as nothing spent: each day with 3
  days either side against those 7 days, averaged by weekday, and each
  weekday pulled toward the others as far as its own noise is of the spread
  between weekdays. The log of each
  day's spend over its weekday's share follows exponential smoothing with a
  damped trend (the trend fades by 8% a day); every pair of smoothing weights
  on a grid is weighted by its likelihood on the days (no trend as likely as
  any trend, the starting level integrated out), and each of the 2,000
  simulated months draws one, draws the day-to-day spread, the starting
  level and the weekday pattern from what the days leave unsure of them, and
  plays the days left out with that model's own errors. So the range is wide where the spend wanders and narrow
  where it is steady. `pace.level` is an average day now and
  `pace.trend_per_day` its change per day. A lone day more than 3.5 robust
  standard deviations off the days around it (at least a 5% spread assumed)
  is left out of the fit and listed in `left_out` as `odd_day`; its spend
  still counts in the month. Two such days in a row the same way are left
  out too when the days after went back; three or more, or two that end the
  history, are a change, and kept. `forecast.spend` is the 10th, 50th and 90th percentile of
  the month: on seeded simulated accounts (steady noise, persistent swings,
  slow drift, a trend, heavy tails, odd days) the month landed between `low`
  and `high` 79% to 86% of the time, and 89% for an account two weeks old
  (tests/Report/Pacing/PaceEngineCalibrationTest.php).
  With `daily_budget` and a `platform`, each simulated day and month left is
  held to the platform's caps, and `capped_share` is how often they bit.
- **Conversions.** Sales per dollar over the last 42 days whose spend is
  whole, recent days counting more, each day's sales those seen plus those
  still to come on its clicks from [Sales still to come](#sales-still-to-come)
  (one sale per click; a day is complete once 95% of its expected sales are
  in), with the days' own overdispersion. The month's sales are those seen,
  those still to come (with their range) and those on the spend still to
  come; `so_far.cpa` is the month's expected spend over its expected sales
  (`cpa_seen` counts only the sales in). Diminishing returns (`elasticity`)
  are read only from complete days. With too many traffic sources for one
  late-sales estimate, the days count only the sales seen, and a note says so. Cost per
  sale and, where the days carry revenue, revenue and ROAS follow. Pacing
  shows monetary results only when the report's revenue amounts reconcile
  with counted transactions in the account currency. Spend and conversion
  pacing remain available when revenue cannot be verified. An observed day
  needs its own revenue evidence, and the month-to-date total needs evidence
  from this month. Earlier days can still inform the forecast.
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

`last_month` is last calendar month's spend under the same filters; it is
`usable` when tracking began by its 7th and it has spend. The API plans
against no budget it was not sent (`budget_source` is `asked` or `null`);
Overview › Pacing, with no budget entered, plans against a usable last
month's spend and says so on the page (`budget_source: "last_month"`).

With no clicks in the 63 days the answer is the month, what was asked, and
`tracked: false` with a note. Nothing is read from an ad platform: the caller
gives the budget, the target, the daily budget and the platform. It asks for
`access_to_campaign_data` (a role without it is a `403`, as Overview ›
Pacing is). Servers that serve it list `features.report_pacing` in
`/capabilities` (1.9.80 and later). In the CLI: `p202 report pacing`; in the
Claude connector: `report_pacing`; in the app: Overview › Pacing.

## Client report

`GET /reports/client?period=lastmonth` writes a window up for a client or a
manager, against the window before it (stepped back as `compare=previous`
steps: last month against the month before, last30 against the 30 days before
it, dates as the same number of days before). A window that ends after now
(this month, or dates running past today) is labelled "so far" and compared
with as much of the window before (as many days and hours on the account's
wall clock), and its last
day, not yet over, is left out of the check for days with no conversions.
With no window it covers last month, whole; `alltime`, or only one of
`time_from` and `time_to`, is a `422` naming `period`. It takes every report
filter, but `show` only as `all` (the default) or `real`, which leaves filtered
clicks and their cost out as the Overview does under Show: real; the report
says which it counted (`clicks_counted`, and `basis`, a sentence printed under
the title). It asks `access_to_campaign_data`, as the Analyze pages do.

A window within 30 days of now is read with its late sales. Each click's
share of its sales in by now is the account's own delay from click to sale,
measured on the converted clicks of the 90 days before those 30 and leaning on
the `days` preset by 20 sales' worth (as [Sales still to
come](#sales-still-to-come) measures it), and a window's share is its clicks'
average; the curve read is the answer's `late_sales`, null when both windows
ended more than 30 days ago. While less than 95% of either window's sales are
in, the figures that rest on conversions (conversions, revenue, cost per
conversion, return, order value, conversion rate) are compared at what they
are expected to reach, the recorded count over the share arrived and never
more than one sale per click; they are marked `not_final`, none of them is
called better or worse, no campaign is, the headline gives the count so far
and the count expected, and `worth_knowing` says how much is in. The days
still waiting are left out of the tracking-gap and trend checks. `data.late_sales`
carries `share_arrived`, `previous_share_arrived`, `complete` and `threshold`.

`data` is the report in parts:

- `headline`, and `what_happened`, `why` and `worth_knowing` as lists of
  sentences. `why` splits the change in cost per conversion (or return) into
  the conversion rate, the click price and the order value; `worth_knowing`
  names two or more days in a row with spend and no conversions where some
  were expected (also in `tracking_gap`), a second half weaker than the
  first (`trend`), and revenue recorded outside the account currency in the
  current or comparison period (`other_currencies` and `previous_other_currencies`).
  Both lists cover the clicks selected by the report filters. Revenue, return
  on ad spend and order value are withheld for a period whose list holds an
  amount that is not 0. Spend and
  conversion comparisons remain available, and the report uses cost per
  conversion when current revenue cannot support a return goal.
- `next_steps`: up to three, each with an `id`, a `title` and a `why`.
- `figures`: spend, clicks, conversions, revenue and the rates, each with its
  `value` (what it is expected to reach), `recorded` (what is in so far; the
  same once the window is complete), `previous`, `change_pct`, `better` (null
  when it is neither), `could_be_chance` and `not_final`, and `value_text` and
  `previous_text` as the report writes them: under 1 with three significant
  figures ($0.003, 0.004%), and two different values never written the same.
  A rate over nothing is `null`, and so are cost per click and cost per
  conversion in a window that recorded no cost, which the sentences then
  neither compare nor explain. A change is called only when it is 3% or more
  and a two-sided test at the 5% level on the counts behind the rate, one
  figure at a time, cannot put it down to chance; the others are marked
  `could_be_chance`, and a
  sentence that gives one says it could be chance rather than calling it
  steady.
- A campaign is named to cut or to grow only when its conversions per dollar
  (or, judged on return with five sales or more, its revenue per dollar) set
  against the rest of the account's pass Holm's step-down at 5% across every
  campaign with at least 5% of the spend: an exact binomial test on the
  conversions, or a log-ratio test whose noise is the sales behind each side
  times the window's measured spread of a sale's value. Over campaigns that
  are in truth alike, a report names one in under 1 in 20 (a seeded
  simulation in the tests measures 0.3% to 4%); the step says so, and how many
  campaigns were compared.
- `campaigns`: the eight with the most spend, each with this window's and the
  last one's figures, then `more_campaigns`.
- `goal` (`cpa` or `roas`; given, or roas when revenue is over a fifth of
  spend) and `target`; `period_label` and `previous_label`; `recorded`, false
  when the window recorded nothing at all.

`text` is the same report as plain text, to paste into an email; `html=1` adds
`html`, a standalone HTML document with its own stylesheet, to send, save or
print to PDF. `client` and `prepared_by` (one line, up to 100 characters) are
printed in both, and `conversion_word` (`lead`, `sale`, `trial`) is what a
conversion is called. `target` is in the goal's unit (money per conversion for
`cpa`, a multiple for `roas`) and needs `goal`.

The figures are `/reports/summary`'s, `/reports/breakdown?breakdown=campaign`'s
and `/reports/timeseries?interval=day`'s, so they match those reports.
`campaigns_truncated` is true when more than 500 campaigns had traffic in a
window. The account-wide comparison still includes all campaigns. The report
omits campaign-level explanations for changes and leaves a campaign's prior
figures null if its row is missing from the truncated previous window. The
report reads totals only, never a visitor's or customer's
details. Servers that serve it list `features.report_client` in
`/capabilities` (1.9.80 and later).

## Account health

`POST /reports/account-health` checks a Google Ads account export against 55
rules and answers what to fix, biggest first. The body is the export as text
(the campaign, keyword, negative keyword, ad and search terms reports as CSV
or tab-separated, one after another, or one Google Ads Editor export; at most
4,194,304 bytes of UTF-8), and optionally the traffic source its clicks were
sent through:

```json
{"export": "Keyword report\n\"November 1, 2026 - November 30, 2026\"\nCampaign,Ad group,Keyword,Match type,Cost,Conversions\n...", "ppc_network_id": 3}
```

Each entry of `data.checks` has an `id`, its `area`, a `status` (`pass`,
`review`, `fix`, `not_checked` when the export lacks what it reads, with
`needs` saying what, or `not_applicable`), the `evidence`, the `items` found,
the spend at stake (`money`, with `money_kind`) and the `fix`. `score` (0 to
100) and `grade` are null until `min_checks` checks could run; `fix_list` is
the fixes as plain text. Money is in `currency`, taken from monetary report
headers, a currency column on rows with monetary data, or explicit currency
codes on amounts. Price asset currencies are ignored. With no reporting
currency, the check uses the account's currency. Conflicting codes return a
422 error.

When several campaign reports overlap, the first reported amount for each
campaign metric supplies that metric. A keyword breakdown can fill a blank
campaign cost or conversion count when the clicks and the other amount
match. Explicit zeros count as reported figures. Incomplete account totals
and any cost per conversion that depends on them are returned as `null`.

The checks for spend with no conversions (`kw-waste`, `st-waste`,
`camp-zero`) compare each row with the rows counted the same way. A
keyword that spent $250 with none where the others sell one per $100 is not
waste on its own: among 200 keywords that all sell alike, about 16 have none
by chance. A row is flagged only when its chance of no sales at the others'
rate, given its spend, is small enough to pass Benjamini-Hochberg at a 5%
false discovery rate across every row tested, so among rows that all sell
alike at most about 5% of exports show one flagged (measured by seeded
simulation in `ZeroSalesTest`). A flagged row's `money` (`money_kind`
`likely_waste`) is its spend less what its sales are still likely to be worth
at the others' rate, shrunk toward the average by how much the rows' sales
vary (empirical Bayes), so it is under the row's spend; each item says how
many sales were expected.

With `ppc_network_id`, the waste checks (keywords and campaigns spending
with no conversions, and campaigns paying far above the average) judge spend
on the sales Prosper202 tracked from that source, not on Google's count. A
keyword takes the sales of Prosper202's keyword of the same text when that
text is on one row of the export (a text in several ad groups keeps Google's
count); a campaign takes those of the `utm_campaign` of the same name, or the
sum of its keywords when every keyword that spent was matched. Either is
matched only where Prosper202 saw between half and one and a half times the
clicks Google counted on it: a keyword Prosper202 saw 1 of 400 clicks of
keeps Google's count, and so does one it saw three times Google's clicks on,
whose extra clicks (and sales) are another account's or another source's. A
matched row is expected sales on the share of its clicks Prosper202 saw: a
keyword whose clicks were 55% tracked is expected 55% of the sales its spend
would bring, so a tracking gap is not called waste. The other checks keep
Google's count, since Smart Bidding, conversion values and conversion
actions are Google's own; search terms keep it too. One more check,
`tracked-gap`, fails when Prosper202's clicks from the source are over one
and a half times the export's (the source covers more than this account:
choose its account), or when its tracked sales on the rows matched are under
half or over twice Google's conversions; it warns when its clicks are under
half the export's (traffic the tracking link does not reach), and when under
95% of the dates' sales are expected in by now by the source's click-to-sale
delay, the curve `GET /reports/late-sales` measures (an assumed delay when
too few sales are measured; `tracked.window.sales_arrived_share` and
`delay_basis`). While the tracked count may be short (under half of
Google's, or under 95% of the dates' sales in by now), a matched keyword or
campaign with no sales tracked that Google counted conversions on is listed
for review, not to pause, with both counts named (`0 tracked; Google
counted 4`), and is left out of the paste list and of the money.

The sales are read over the dates in the export's report titles, or
`time_from` and `time_to` (or `period`). Google Ads reports each day in the
Google Ads account's time zone: give it as `export_time_zone` (an IANA name)
and the dates are read in it; otherwise they are read in the Prosper202
account's zone, and `tracked.window.time_zone_from` says `prosper202`.
`ppc_account_id` narrows the sales to one of the source's accounts; without
it, the account the export names in its Account or Customer ID column is
read when it is one of the source's (`tracked.ppc_account.from` is
`export`), and every account otherwise. Prosper202's revenue in another
currency than the export's never stands for Google's conversion value
(`tracked.conversions.revenue_currency_matches`). `data.tracked` says what
was matched, and each scored check's `judged_on` (`google`, `prosper202` or
`mixed`) whose count it used.

The route asks the `reports` read scope and `access_to_campaign_data`, stores
nothing and changes nothing in Google Ads; it is not stageable and takes no
`dry_run`. A malformed field, an unknown key, a source or account that is not
the account's, an export with no Conversions or Clicks column when a source is named, an
export of more than 25,000 rows or in more than one currency, an
`export_time_zone` without a source or with `period`, or an export with no
dates and none given is a `422` naming the field. Servers
that serve it list `features.account_health` in `/capabilities` (1.9.80 and
later).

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
  income per sale over every sale measured, the days' and the history
  window's together, so one recent sale does not price the rest. Income is
  net of the refunds recorded so far; refunds still to come on recent sales
  are not estimated.

The method is a gamma-Poisson projection with the account's own clicks as
the exposure and a curve measured per source. Prosper202 computes it
itself and sends nothing anywhere. For a role without
`access_to_campaign_data` the counts and money are null and the ratios
(cost per sale, ROI, share arrived) stay, with `masked: true`, as in the
other reports.
Servers that serve it list `features.report_late_sales` in `/capabilities`
(1.9.80 and later). In the CLI: `p202 report late-sales`; in the Claude
connector: `report_late_sales`; in the app: Overview › Late Sales.

## Media buyer skills

`GET /reports/skills` lists the media buyer skills and `GET
/reports/skills/{id}` answers one, written for the settings sent. A skill is
a `SKILL.md` in the Agent Skills format that Claude Code and claude.ai read:
instructions for an AI assistant to do one job with this install's report
tools. They are `ad-account-audit`, `weekly-performance-review`,
`search-terms-cleanup`, `creative-fatigue-check`, `pause-hold-or-raise` and
`chatgpt-ads` (1.9.80). Each answer's `since` is the first version whose
tools the skill can rely on, and the skill's text has the assistant check it.
How often `pause-hold-or-raise`'s decisions are right is measured in
[Agent playbooks](../features/agent-playbooks.md). A skill that may propose
changes lists their tools in `proposes`; it has the assistant preview each
with `dry_run: true` and make it only on the user's yes.

| Parameter | Meaning |
| --------- | ------- |
| `business` | `leads` (default), `store`, `saas` or `app`. A store is judged by return on ad spend, the others by cost per conversion |
| `target` | The cost per conversion to stay under, or a store's return on ad spend as a multiple (`2.5`). Above 0, at most 4 decimals; unset, the skill has the assistant ask |
| `currency` | Three letters; default the account's currency |
| `conversion` | What the account calls the conversion that counts (`booked call`); default lead, purchase, trial or install |
| `late_days` | 0 to 90 (default 3): how long after the click a sale can arrive; the latest days are read as incomplete |
| `week_start` | `mon` (default) or `sun` |
| `source` | `current` (default): a signed update where one is in use; `bundled`: the skill as this release shipped it |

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
serve these routes list `features.report_skills` in `/capabilities` (1.9.80
and later).

### Signed skill updates

A skill with a `version` (today `chatgpt-ads`) can be updated between
releases, so its steps keep up with the ad platform it works on. An update is
the skill's text signed with a key this release trusts; Prosper202 installs it
only when the signature, the format, a version newer than the one served and
the Prosper202 version it needs all pass, and checks it again each time it is
served. A skill whose update fails is served as shipped. The hourly cron asks
my.prosper202.com once a day. While the server cannot check an update
(`ready` false: no sodium extension, or no key the release trusts), nothing
is fetched or used.

- `GET /reports/skills/updates`: each skill's `mode`, `shipped_version`,
  `served_version`, `source`, and `not_used` or `last_problem` when an update
  is not served.
- `POST /reports/skills/updates/check` with `{}` or `{"skill": "chatgpt-ads"}`
  checks now and answers what each check found (`installed`, `none_newer`,
  `refused`, `failed` or `skipped`). Only skills in auto mode are fetched,
  even when named. If the mode or stored update changes while the request
  is in flight, the answer is `skipped` and the newer state is kept. Admins only.
- `PATCH /reports/skills/updates/{id}` with `{"mode": "pinned"}`: `auto`
  (default) checks and serves a verified update, `pinned` keeps the update in
  use and fetches nothing, `off` serves the skill as shipped. Admins only.

Servers that serve these routes list `features.report_skill_updates` in
`/capabilities` (1.9.80 and later). The format and how signing keys are added
and retired are in `RELEASING.md` under "Signed skill updates".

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
period's revenue is in the account's currency. The other reports state the
account's `currency` beside it.

From 1.9.80 amounts in different currencies are never added together:

- `total_income` is the revenue in the account's currency alone, in a row and
  in a total. Each row states its `currency`.
- A row whose clicks also earned in another currency has its own
  `other_currencies`, in the same shape. A row without the key has none.
- `total_net`, `epc` and `roi` are `null` where `other_currencies` holds an
  amount that is not 0: nothing converts it, so the profit is not known.
  Sorted by one of these, such rows come last.
- Clicks, click-throughs, leads and cost are counted once, in the row itself.
  `total_leads` includes the clicks whose sale was in another currency, so do
  not add `conversions` to it.
- Income from before the conversion ledger is under the currency its
  conversion's row records, or, where no row was left, the one the account
  counted in at the click (`null` while the account holds conversions that
  recorded none).
- The list covers the clicks the report's filters select. Before 1.9.80 it was
  the account's for the period, and the totals added the amounts as recorded.

See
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
Day and Week Parting, Rotator Breakdown, every Analyze report and Custom
Variables) and say how far the spend data reaches above their figures. So do
the [attribution breakdown](13-attribution.md) and its exports, the
[LTV breakdown](20-ltv.md)'s spend, and the
[money-loss alert](../features/money-loss-alerts.md) for spend with no
conversions. A page reading every
account's clicks at once costs them at CPC, as the ledger is an account's,
and the legacy v1 and v2 reports API keeps to each click's CPC.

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
