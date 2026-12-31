# Customer lifetime value (LTV)

LTV follows a *customer* — a person or account identified by your own id —
across every sale, renewal and refund, rather than a click. Its revenue
ledger is fed three ways:

| From | How the customer is named | Endpoint |
|---|---|---|
| A conversion on a click | `customer_ref` / `customer_id` on the conversion, the customer already linked to the click, or the account's customer c-param | `POST /conversions` ([Conversions](10-conversions.md)), the pixels and postbacks with `cust=` |
| Revenue from another system (an ESP order, a membership charge) | `customer_ref` or `customer_id`, required | `POST /ltv/revenue` |
| A subscription and its renewals | `customer_ref` or `customer_id`, required | `POST /ltv/subscriptions`, `POST /ltv/subscriptions/{ref}/events` |

Everything else on this page reads that ledger (totals, cohorts, MRR,
predictions), keeps the customer record (CRM fields, aliases, custom
fields, companies), or sends it on (webhooks).

## Rules that hold for every LTV route

- **Scopes.** Reads need `ltv:read`; writes and deletes `ltv:write`.
- **Role permissions.** The key's user's role must also hold `access_to_campaign_data` for every read and for revenue, event, subscription and next-offer impression writes, `access_to_setup_section` for customer, company and product writes, and `access_to_api_integrations` for field, webhook and integration writes and for reading webhooks, their deliveries and integrations; otherwise the answer is 403.
- **Strict bodies.** A key a route does not take is a `422` naming it and
  listing what it does take; so is a key inside a nested object
  (`items.0.qty`, `aliases.0.tpye`, `customer_crm.frist_name`). Numbers are
  read, never cast: `"abc"` is refused, not stored as 0; a time is unix
  seconds (`"2026-10-07"` is refused, not dated 1970). Several refusals come
  back in one answer, and nothing is written.
- **Flags** (`is_required`) are a JSON `true`/`false`, or `1`/`0` and the
  strings `"true"`/`"false"`/`"1"`/`"0"`; anything else (`"no"`) is a `422`.
  They used to make every non-empty string true.
- **Only a merge and the offer pools are stageable.** `?staged=1` records a
  customer or company merge, or `PUT /ltv/offer-pools`, as a proposal; on any
  other LTV write it is a `422` ("This write
  cannot be staged"), and `p202 ltv …` refuses `--staged` before it sends
  anything.
- **No `Idempotency-Key`.** LTV writes do not honor the header. Their own
  keys make a retry safe: `idempotency_key` on revenue, `transaction_id` or
  `idempotency_key` on a subscription's renewal or refund, the reference on
  an upsert (customers, subscriptions, products). A key replays only the
  request it recorded: the same key with a different body is a `422` naming
  the key and what differs, and records nothing.
- **Deletes preview.** `DELETE …?dry_run=1` on any LTV delete answers what
  it would remove and keep (`"dry_run": true`, the record, the cascade) and
  writes nothing.
- **Money is the account's currency.** A `currency` other than the
  account's is a `422`; multi-currency is not supported.
- **Every `422` names its field.** `field_errors` holds the body or query
  field to fix, by its place in the body (`amount`, `items.0.quantity`,
  `custom_fields.tier`, `aliases.1.value`, `source_customer_id`). Refusals
  the repositories made used to come back with the message alone ("amount
  must not be negative for purchase events", an unknown custom field, a
  reserved `idempotency_key`). A refusal by the state of a record rather
  than by a field (a company with customers attached, a merge another
  request got to first) is a `409`, and a failure of the server a `500`,
  never a `422`.

## Naming the customer

The writes that need a customer take the same four keys:

| Key | |
|---|---|
| `customer_id` | The customer's internal id (`GET /ltv/customers`, `p202 ltv customers`); it wins over `customer_ref`. Another account's id is a `404` |
| `customer_ref` | Your id for the customer. The customer holding it is found, or one is created for it |
| `customer_ref_type` | What `customer_ref` is: `email_md5`, `email_sha256`, `esp_id`, `merchant_id`, `subid` or `custom` (the default). Email digests are checked for their form |
| `customer_crm` | An object of CRM fields applied only when this call **creates** the customer (`first_name`, `last_name`, `email`, `phone`, `company`, `address_line1`, `address_line2`, `city`, `region`, `postal_code`, `country`). Change an existing customer's with `PATCH /ltv/customers/{id}` |

A write that needs a customer and names none is a `422`
(`customer_id or customer_ref is required`).

## Reads

| Method | Path | |
|---|---|---|
| `GET` | `/ltv/summary` | Customers, total revenue, refunds, orders, average LTV, AOV, repeat rate, MRR, active subscriptions |
| `GET` | `/ltv/customers` | Customers with their rollups, paginated |
| `GET` | `/ltv/customers/{id}` | One customer in full: CRM, aliases, custom fields, recent revenue events, subscriptions |
| `GET` | `/ltv/customers/{id}/engagement` | Browsing and instrumented events (`days`, 1–365, default 90) |
| `GET` | `/ltv/customers/{id}/next-offer` | The customer's next-offer recommendation, with why |
| `GET` | `/ltv/breakdown` | LTV by acquisition dimension (`by`: `campaign`, `ppc_account`, `landing_page`, or `product`) |
| `GET` | `/ltv/cohorts` | Revenue by acquisition month and months since first seen (`months`, 1–24, default 6), in the account's timezone |
| `GET` | `/ltv/mrr` | Active MRR/ARR, status counts, monthly churn with its inputs |
| `GET` | `/ltv/predict` | A deterministic LTV projection with its guards and inputs (`by` as for breakdown) |
| `GET` | `/reports/payback` | Payback months and LTV:CAC per traffic source (below; a reports read) |
| `POST` | `/reports/payback/learning` | Fit the account's payback model now (below; a reports write) |
| `GET` | `/ltv/products` | The product catalog, newest first |
| `GET` | `/ltv/subscriptions` | Subscriptions joined to customers (`status`: `trialing`, `active`, `past_due`, `paused`, `canceled`) |
| `GET` | `/ltv/companies` | Companies (ABM accounts) with live rollups |
| `GET` | `/ltv/abm`, `/ltv/abm/company?name=` | Companies ranked by engagement; one company's detail (`days`, 1–365) |
| `GET` | `/ltv/fields` | Custom field definitions |
| `GET` | `/ltv/webhooks`, `/ltv/webhooks/{id}/deliveries` | Webhooks (never their secrets); one webhook's delivery log |
| `GET` | `/ltv/integrations` | Integration records with their config |

**The window** (summary, customers, breakdown, predict) is the customers'
acquisition: `period` — `today`, `yesterday`, `last7`, `last14`, `last30`,
`last90`, `thismonth`, `lastmonth`, `thisyear`, `lastyear`, `alltime` —
counted from the account's midnight, or `time_from`/`time_to` as the
reports take them (unix seconds, a date in the account's timezone, or a
time with its offset). Anything else is a `422` with the list: `period=0`
and `period=last7d` used to answer over all time as though they were the
window asked for.

**A breakdown's `spend`**, and the `cac` and `ltv_cac` worked out from it, is
the cost of the dimension's clicks in the window as the reports cost them: a
click's share of what the platform billed where the
[spend ledger](11-reports.md#cost-from-the-spend-ledger) has its ad and hour,
its CPC otherwise. The answer then carries `spend_ledger`, as a report does.

**Custom-field filters** (the same four reads): up to three `cf.<key>=value`,
or `cf.<key>.min=` / `cf.<key>.max=` for a number or date field. A key that
is not a field is a `422` naming it (`cf.nope`).

**Lists** take `limit` (1–500, default 50) and `offset`; `GET
/ltv/customers` also takes `sort` (`total_revenue`, `order_count`,
`last_activity_time`, `first_seen_time`, `mrr`), `dir` (`ASC`/`DESC`), `q`
(reference, email, company or name contains) and `segment` (`repeat`: two or
more orders; `subscribers`: an active subscription; `at_risk`: a past-due
one). A value off a list, or a `limit` that is not a whole number in range
(`abc`, `1000`), is a `422` naming the parameter and its range — never one
row, never the first 500 read as all of them. Every answer to a request that
takes `offset` (customers, breakdown, abm, products, companies,
subscriptions) carries `truncated`: `true` when rows remain after the page,
`false` on the last one, a page of exactly the remaining rows included. Read
on with `offset` plus `limit` until it is `false` before summing or ranking.
`breakdown`, `abm` and `products`, which have no `pagination`, also answer the
`limit` and `offset` of the page.

**Currencies.** Revenue, refunds and MRR are in the row's `currency`, the
account's. An event or subscription recorded in another is never added to
them: the row (and `summary`, `mrr` and each cohort) lists it in
`other_currencies` (`currency`, `total_revenue`, `refunded_amount`, `mrr`),
which a row in one currency does not have. Counts are of everything.
`avg_ltv`, `aov`, `ltv_cac`, `avg_revenue_per_customer`, `ltv_per_customer`
and the projection are `null` where revenue in another currency would be part
of them (the projection then says `not_projected_across_currencies` in
`caps_applied`), and customers sort by the revenue in the account's currency.
In `GET /ltv/subscriptions`, `currency` is the subscription's own and
`customer_ltv` is in `customer_ltv_currency`.

**Numbers.** Every `/ltv` read answers money, averages and rates as a JSON
number and a count or a unix time as an integer: a customer's
`total_revenue`, `refunded_amount` and `mrr`; in the detail each
subscription's `amount` and `mrr`, each revenue event's `amount`, and each
line item's `quantity` (a measure, so `1.5` as well as `2`), `unit_price`
(`null` when the line was sent without one) and `amount`; in the engagement
each campaign's `conversions` and each event's `event_value` (a number, or
`null`); a subscription's `amount`, `mrr` and `customer_ltv` in
`GET /ltv/subscriptions`; every amount and rate of `GET /ltv/breakdown`, with
`total_orders` (or, by product, `orders`) an integer and a product's `units`
a number; a product's `price` (`null` when it has none); a company's
`total_revenue` and `mrr`, with `order_count` and `last_activity_time`
integers; and the ABM views' money and `avg_time_on_page`,
`avg_scroll_depth` and `avg_video_pct`. Until 1.9.79 each of these answered
MySQL's decimal text (`"54.12500"`, a quantity of `"1.500"`, conversions of
`"1"`, an order count of `"4"`, a company's last activity of
`"1793183200"`), while the summary, the cohorts, MRR and the projection
answered numbers. A reference, an alias, a transaction id, a sku, a product key, a name
or a postal code stays a string, digits or not. A customer's
`custom_fields` is an object keyed by field, `{}` when it holds no value (it
was `[]`, a list). `docs/openapi.yaml` gives each field's type, one schema
per read (`LtvSummary`, `LtvCustomer`, `LtvCustomerDetail`,
`LtvSubscription`, `LtvAcquisitionBreakdownRow`, `LtvProductBreakdownRow`,
`LtvProduct`, `LtvCompanyRollup`, `LtvAbmAccount`, `LtvAbmContact` and the
rest).

```bash
p202 ltv summary --period last30
p202 ltv customers --search acme --segment repeat --sort total_revenue
p202 ltv customers --cf plan=pro --cf score.min=50 --all
p202 ltv customers 42
p202 ltv breakdown --by campaign --period thismonth
p202 ltv cohorts --months 12
p202 ltv predict --by ppc_account
p202 ltv subscriptions --status past_due
```

### Payback and LTV:CAC: `GET /reports/payback`

How many months each traffic source takes to earn back what a new paying
customer cost, what a customer is worth against that cost, how sure each
figure is, and what to do about the source. It is served under `/reports`, so
it needs `reports:read` and the access_to_campaign_data permission, not
`ltv:read`: it answers per source and names no customer, so an AI connection
reads it without being given customers' records. Analyze › Payback in the app
and `p202 ltv payback` answer the same. A scheduled cancellation uses the
subscription's prior billing status until its effective time. If an older
cancellation lacks that status, the report returns `422` while it is pending.

- **Cost per paying customer** (`cac`): the source's `total_cost` in the
  window, as `GET /reports/breakdown` states it, over the new customers
  acquired in the window whose first click (at its latest visit) came through
  that source and who have paid. A customer is acquired when that click was
  made, the time its spend is counted at, or when first seen if that came
  first or there is no click. Paid means revenue a refund has not taken back, or an
  active or past-due subscription that bills. Sign-ups who never pay are left
  out (`new_identified` counts everyone identified); customers still on a
  trial are counted apart (`new_on_trial`) and widen the low end of the
  range, since some will pay. The window is `period` (default `last90`) or
  `time_from`/`time_to`, never both (`422`). Analyze › Payback opens on the
  reports' shared range, or on the last 90 days when that range is shorter
  than 28 days and was not picked on the page, and says so.
- **Revenue per account** (`measured.arpa`): billing subscriptions' MRR in the
  account's currency over the paying customers today. Customers who have
  stayed for years have already expanded, and the model grows a new
  customer's revenue by expansion from the first month, so it starts from
  `arpa_start`: each subscription's MRR taken back by `survivor_growth_used`
  for every month it has billed, up to the model's horizon. That rate is how
  a staying customer's revenue grows a month (expansion less contraction, at
  most 5%), times `growth_weight`: customer-months of history over that plus
  150, so a handful of customers' upgrades count for little and hundreds'
  for nearly all. The part not believed comes off expansion too, so the
  start and the growth from it move together and an error in the rate
  largely cancels. Revenue that shrinks takes nothing back, since revenue
  churn already charges it. Refunds come off that (`measured.refund_rate`,
  refunded over billed subscription revenue over the last six complete
  months; `arpa_kept` is what the model is given).
- **Customer churn**: cancellations in the last 90 days over the months
  subscriptions were billing in them, each counted from its first payment (or
  the window's start) to its cancellation (or now): `canceled_in_window` over
  `exposure_months`. A trial cancelled before it paid is no churn. An account
  that records no subscription payments has nothing to tell trials apart by,
  so its subscriptions bill from their start.
- **Revenue churn and expansion**: each customer's monthly-billed revenue month
  on month over the last six complete months in the account's timezone, a
  month's revenue being each subscription's largest payment in it (two
  renewals in one month are one month's price, and a prorated upgrade charge
  beside the new price reads as the new price). Refunds are left out here,
  since they come off revenue per account already. A
  customer's first paid month is often an introductory price, a prorated part
  or a setup fee, so its step to the next month is neither expansion nor
  contraction (leaving after it is still churn). A renewal paid late, such as
  a retry after a failed charge, can land in the next month, so a customer is
  counted as lost only after paying nothing in two months running (this month
  so far counts as the second), the month with nothing counts at the month
  before's revenue (they could have left in it), and the month after such a
  gap is neither contraction nor expansion. Expansion is cut back where
  it would retain more than 120% of a year's revenue (`expansion_capped`)
  and by the growth `growth_weight` does not believe (`expansion_weighed`);
  `expansion_measured` is the figure before.
- **Small sources**: a source's own rates are blended with the account's,
  weighted by how much history it has: the account's churn counts as 60
  months of subscriptions in every source, so a source with little history
  reads close to the account and one with years of it reads as itself
  (`measured.own_share`, and `basis`: `source` at half or more, `blended`,
  or `account` with none of its own).
- **Likely ranges** (80%): `cac_low`/`cac_high`, `payback_low`/`payback_high`
  and `ltv_cac_low`/`ltv_cac_high` come from how many customers the cost is
  over and the churn's counts, the two combined. Churn's range is the 10th to
  90th percentile of Gamma(`churn_events`, `churn_exposure`): the
  cancellations and billing months it rests on, half a cancellation added,
  and for a source at most 60 months of the rest of the account's, so a
  source never counts its own history twice. A row with `low` confidence is
  marked on Analyze › Payback.
  `confidence` is `high` when the high end is at most 1.6 times the low,
  `medium` to 3 times, `low` beyond.
- **Verdict**: `scale` (LTV:CAC at least 3 even at the low end, paid back
  within 12 months at the high end), `keep` (at least 1 at the low end),
  `cut` (below 1 even at the high end), or `unsure` (it could land either
  side of 1; `customers_to_settle` is how many more new paying customers at
  this cost would settle it, or null when more customers alone will not).
  `verdict_reason` says why in a sentence. `summary` counts the page's
  verdicts with the spend each holds, and names the best and worst source.
- **Gross margin** is the one figure Prosper202 cannot know:
  `gross_margin_pct` (above 0, up to 100). Left out, the margin the account
  saved on Analyze › Payback is used (`settings.gross_margin_source` is
  `saved`); with none saved it is a `422` naming the field.
- `other_spend` (spend no click carries: salaries, tools) moves the account's
  `blended` figure; `horizon_months` (12–240, default 60) is how far ahead
  lifetime value counts gross profit. That profit is not discounted to today
  (`settings.ltv_basis` is `undiscounted`). Each is a plain decimal: `80`,
  `12000.5`; `80%`, `1e3` and `-5` are `422`s naming the field.

Each row also answers `payback_months` (`null` when it does not pay back in
600 months), `cash_payback_months` (yearly plans counted when paid),
`simple_payback_months`, `ltv`, `profit_per_customer`, `payback_mark` and
`ltv_cac_mark`, `levers` (what cutting cost 10%, raising revenue per account
10%, cutting churn 10%, five more points of margin, half a point more
expansion or 20% more customers on yearly plans would make of it), and
`measured`. A row that cannot be judged (no spend, or no paying customers to
measure) has those `null` and `problems` saying what is missing. `total` is
the account's: `paid` (the spend over the customers whose source spent) and
`blended` (with `other_spend`, over every new paying customer), each with its
ranges and verdict, `main`, the `curve` of cumulative gross profit and cash,
and `unattributed_spend` and `untracked_new_customers` for what no source
carries.

```bash
p202 ltv payback
p202 ltv payback --gross-margin-pct 75 --by campaign --period last30 --json
```

#### The fitted model: `learning`

The figures above are measured: one churn rate per source over the last 90
days, held for life. Once the account's payback model is fitted, each row's
`ltv`, `ltv_cac`, `payback_months`, `cac` and their ranges, `confidence` and
`verdict` are the model's forecasts instead, the measured ones stay under
`learning.baseline`, and `customers_to_settle` is `null`. The hourly
maintenance refits each account once a day within a 45-second budget;
`POST /reports/payback/learning` (empty body, `reports:write`) fits it now
within the same budget and answers what it fitted, a `500` that keeps the
model fitted before it, or a `409` while another fit of the account runs
(`details.running_by`: `maintenance` or `request`, `details.running_since`).
A fit that fails is tried again an hour later, then after twice as long
each time it fails again, at most a day; `learning.last_failure` says why
the last one failed and when the next is due. The model is fitted from the
account's own customers, in its currency, and stored in
`202_payback_learning`. Individual customer records and the fitted model
stay on the installation. A book of more than 25,000 subscriptions and buyers is fitted on a
sample of whole customers, the same ones on every fit, and `learning.counts.sampled_share` gives the
share read (absent means every customer): a sampled fit's forecasts,
ranges and cost ceilings can differ from a fit on every customer.

A measured problem stops the model's figures on a row unless it is only
about too little history (`learning.problem_decisions` gives each
problem's cause and decision, `learning.blocked_by` the ones that
stopped it):

| Cause | Decision |
|---|---|
| `no_churn_measured`, `no_active_subscription` | `history`: the model's figures stand |
| `refunds_took_everything`, `other_currency`, `gross_margin`, `churn_out_of_range`, `everyone_stopped_paying`, `paid_customers_exceed_all`, any other | `blocks`: the measured figures and problems stay |
| `no_cost` | the lifetime value is the model's; the ratios stay empty |
| `partial_costs` | `ratios`: the lifetime value is the model's; the ratios, verdict and cost per customer stay empty and the problem stays |

`partial_cost` is read from the day-by-day cost of each source over the
range: a source with cost on some days and, on others, 5 or more clicks with
no cost recorded has a cost per customer that would read as lower than it
is, so every figure resting on it is left empty and the problem names the
days and clicks. When the day-by-day series of every source is longer than
the reports' 2000 rows, each costed source on the page is read on its own,
and a range of more than 2000 days is then refused (`422`, `time_from`).

Inputs that look incomplete do not stop the figures but leave them at
`low` confidence with an `unsure` verdict (`learning.input_warnings` on a
row; `learning.input_checks` for the account): `data_gap` (a month with
next to no payments between full ones), `refunds_missing` (no refund or
chargeback against 500 or more payments over a year or more) and
`other_currency` (the source's subscriptions billing in another currency,
not counted).

- **How long subscribers stay** (`learning.churn_model`): a shifted-beta-
  geometric curve (churn that falls as the customers who were going to leave
  have left), fitted by maximum likelihood with a weak prior on the
  account's monthly subscriptions, or one constant rate measured on the last
  six months of renewals. Which one is used is decided by backtest: as of
  each of the last 18 month ends, both are fitted on what was known then and
  forecast that month's new customers' revenue, and the one off by less
  (mean absolute log error, `scores`) is chosen. Fewer than four scored
  forecasts keep the constant rate. Yearly plans renew at a yearly rate
  estimated from their own renewals, weighted against the monthly curve.
  A cancellation counts once its paid period has ended; one before then is
  still a customer for the months already paid.
- **How often buyers come back** (`learning.repeat_model`): customers who buy
  without subscribing are fitted with BG/NBD (repeat purchases while still a
  customer) and Gamma-Gamma (what each purchase is worth), or one constant
  rate when that forecast the last six months better.
- **Small sources** (`learning.credibility`, and each row's
  `learning.credibility`): each source's churn (cancellations against
  expected), revenue, yearly share, buyer share, repeat rate and first
  purchase are weighted against the account's by Bühlmann-Straub
  credibility: `z = weight / (weight + k)`, where `k` is the account's
  process variance over the variance between its sources, both estimated
  from the data (`basis` says from what). Sources that really differ get
  their own figures sooner; sources that do not stay near the account.
- **Seasons**: the calendar month
  a subscriber signed up in, against the same month of other years. A
  month is indexed only once the history holds a cohort of it begun 12 or
  more months ago, each cohort read over its first 12 renewals and weighted
  by credibility; with less history there is no index.
- **The first week** (`learning.early_signals`): whether a subscriber started
  on a trial, was refunded in the first week, paid more than once in it,
  and how the first payment compares with the account's, are learned as
  predictors of churn by a ridge-regularised Poisson model whose penalty is
  chosen by five-fold cross-validation (a large penalty means the signals
  did not predict). A source's recent subscribers' first weeks move its
  forecast (`learning.early_signals.survival_12m_relative` on a row). A
  first week still running counts as what it may yet show (a refund not
  yet seen at the account's chance of one still coming), and trials not yet
  paid count at the share of trials that pay, so a source in its first
  weeks does not read as one whose customers never refund or never trial.
  The cost per customer counts a customer still on a trial at the share of
  the source's own trials that pay: the spend bought them too. A trial
  counts toward that share once it began 45 or more days ago, paid or
  not, and a source's share is weighted against the account's by
  credibility (`learning.credibility.trial_conversion`), so a source with
  no ended trials of its own takes the account's. A trial still running is
  counted at the chance that one that far in pays: of the account's ended
  trials still running that many days in, the share that went on to pay,
  with the source's share in place of the account's (a trial running
  longer than any that ended counts at the share itself). The range takes
  the spread of that share between sources (at least a tenth of it), so a
  source most of whose customers are still on a trial shows a wider cost
  per customer.
- **New sources** (each row's `learning.young`): a source first seen 90 or
  more days after the account's first subscriber, within the last year, is
  a launch. Until its own cancellations carry its figures (churn `z` below
  0.3, `young: true`) they are the account's, moved by its first weeks, and
  `label` says so. Where the account has 3 or more earlier launches first
  seen 150 or more days ago with 30 or more subscribers, each (the 20 most
  recent) is read twice: as it looked 7 and 14 days in (the account's
  figures moved by the first weeks its subscribers had shown by then) and as
  it turned out. The mean of
  the log of turned out over looked (`shift`, as a share), with one launch's
  worth of no shift added, moves a young source's figures, and their spread
  (`spread`, a log standard deviation, the mean's own uncertainty included)
  widens its ranges, both in proportion to the share of its figures its own
  history does not carry (`weight`, `1 - z`). With fewer launches (`basis:
  default`) nothing moves it, its ranges widen by a log spread of 0.10, and
  a young source's verdict is `unsure` at `low` confidence: it is not judged
  on the account's figures alone.
- **Track record** (`learning.backtest`): the backtest forecasts scored at 3,
  6 and 12 months against what the customers paid: median error, mean
  error and how often the outcome fell inside the 80% range, in one
  sentence (`track_record`).
- **Corrections**: a lean in past forecasts is corrected by a factor
  shrunk toward none by how few forecasts it rests on
  (`learning.bias_correction`), and when past 80% ranges held the outcome
  less than 80% of the time, every range is widened by the factor that
  would have made them hold (`learning.range_calibration`, conformal,
  from 10 scored forecasts).
- **Ranges** come from 200 draws of the model's parameters, each
  customer's own ups and downs and the cost per customer.
- **The most a customer can cost** (each row's `learning.cac_ceiling`): the
  lower of the cautious (10%) LTV over `target_ltv_cac` (default 3) and the
  cautious gross profit within `payback_window_months` (1–60, default 12),
  with `headroom` against today's cost.
- **Predicted value** (each row's `learning.predicted_value`, and
  `total.learning`): what a new paying customer from the source is
  predicted to bring in over 12 months and over `horizon_months`, with its
  range. It is shown only (`sent: false`).

`learning.status` is `fitted`, `stale` (fitted more than two days ago),
`none` (nothing fitted yet) or `unusable` (`reason` says why); with `none`
or `unusable` the figures are the measured ones. `learning.caveats` names
what the model takes as it is: each source's plan mix (read from its
recent customers) and refunds (counted where they land; refunds never
imported cannot be seen). `learning.prior` names
the prior each part was fitted against: Prosper202's defaults, then the
account's own fit; a slot for a shared benchmark is left empty.

```bash
p202 ltv payback refit
p202 ltv payback --payback-window-months 6 --target-ltv-cac 4 --json
```

## Retention and LTV curves by cohort: `GET /reports/cohort-curves`

How long customers stay, by the month they first paid, and what that is
worth over 12, 24 and 36 months. It answers counts, rates and money per
cohort or traffic source and names no customer, so it is a reports read:
`reports:read` and `access_to_campaign_data`, not `ltv:read`, and the MCP
tool `ltv_cohort_curves` is offered by the hosted connector too.

- **A cohort** is the month of a customer's first payment (a
  purchase, renewal or one-time payment above zero) in the account's
  timezone, each payment dated by the offset in force at its own moment.
  The window is the `months` complete months before this one (2–60, default
  24); the month in progress is left out.
- **Active** runs from the first payment through the later of the last
  payment and what a subscription covers: today for one that is active or
  past due, the end of the paid period for one that was canceled or paused.
  A yearly subscriber is active through the year paid for. Trials do not
  count. A merged customer is read through the one it was merged into.
- **Customers refunded in full** (refunds and chargebacks equal to every
  payment, in each currency they paid in) are left out of the cohorts and
  of revenue, and counted in `total.refunded_customers`: a sale taken back
  whole was not a customer staying.
- **Maturing months.** A customer without a subscription who pays every
  three months looks gone in the two months after each payment. Counting
  those months as churn would cut recent cohorts short and make newer
  cohorts look worse than older ones. So the report reads how far apart
  customers' payments fall and counts active customers only through
  `window.settled_through`, `window.maturing_months` months before the last
  complete month: the fewest months that leave at most about 5% of active
  customer-months uncounted. Revenue is still read to the last complete
  month. With monthly payers or subscribers it is 0.
- **The curve** is a shifted-beta-geometric fit over every cohort (each
  customer has a monthly chance of leaving; the chances vary across
  customers), extended to 36 months. Each cohort's own curve is pulled
  toward the account's, so a cohort with a month or two of history leans on
  the others. Its band, `low` to `high` in `total.curve`, is the 10th to
  90th percentile of refits on cohorts drawn again: it allows for which
  cohorts there happened to be, not for the curve's shape being wrong.
- **Lifetime value** is what each cohort was paid in each month of its age
  (revenue is known in full once a month is over), a younger cohort's months
  still to come carried forward by how revenue grew, month of age by month
  of age, in the cohorts that have reached them; past the oldest cohort it
  follows a decay fitted to revenue per starting customer. It is discounted
  by `discount_rate_pct` a year (0–50, default 0). Without
  `gross_margin_pct` no margin is assumed and the value is revenue, not
  profit (`settings.value_basis` is `revenue`); with it, the value is gross
  profit (`gross_profit`). Revenue is the account currency's events, refunds
  and chargebacks subtracting; events in another currency are counted in
  `other_currency_events`, not added. `revenue_first_month` and
  `revenue_per_active_month` are given to read; the value is not worked out
  from them.
- **Months active** are read the same way from the customers counted
  active, through `total.months_active_settled_through`: since each cohort's
  last counted month is carried into every month after it, they stop where
  at most about 1% of active customer-months can be missed, earlier than
  retention's 5%.
- **The ranges** (`low` to `high` on months active and lifetime value) are
  meant to hold the true value 9 times in 10 (`total.range_level`). They
  come from 200 seeded redraws of each cohort's customers, each carried
  forward again, so the same data gives the same answer, and where months
  are past the oldest cohort they also take in a decay that stops
  flattening. Simulated with two years of cohorts in three kinds of
  account, the value was within 2% of the truth on average and the range
  held it 89 to 97% of the time at 12, 24 and 36 months. The figure this
  replaced (months active times one revenue rate) read up to 12.5% high at
  36 months, and its range held the truth as rarely as 0 times in 100.
- **What they do not allow for.** The value assumes newer cohorts go on as
  older ones did at the same age. Where a third of the customers joined
  leaving faster, it read 3% high at 12 months and 11% high at 36, and the
  range missed: a change for newer customers (a price, an offer, a source)
  shows in the newer cohorts' rows and in `trend` before it shows here.
  Months active read short while an account is young and its customers go
  months between payments (10% short at 12 months with eight months of
  cohorts), and with fewer months the range is wide.
- **A deleted conversion** was never a payment: its sale and the entry that
  took it back are both left out, so it neither makes a customer nor moves
  a month's revenue. A sale a revival posted again counts from the revival.

| Parameter | |
|---|---|
| `by` | `cohort` (default: one row per cohort), `ppc_network`, `ppc_account` or `campaign` (one row per source of the customer's first click, read at that click's latest visit; customers with no source, or a source that is not the account's, are the row with `id` `null`) |
| `months` | Cohort months to read, ending with last month: 2–60, default 24 |
| `gross_margin_pct` | Above 0, at most 100. Prosper202 does not know your margin, so ask for it rather than guess |
| `discount_rate_pct` | At least 0, at most 50 |
| `limit`, `offset` | Rows per page: 1–60 by cohort (default 60), 1–50 by source (default 10, most customers first). `truncated` says whether rows remain |

A value off its list or range, or a number written any other way (`80abc`,
`1e2`, `80%`), is a `422` naming the parameter; nothing is read.

A cohort row carries `customers`, `months_observed`, `months_maturing`
(the last of those months not counted yet), `active` and `retention` per
month since the first payment through `settled_through` (month 0 first),
`revenue` per month, `revenue_per_customer`, `few_customers`, `projected_retention`
(months 1, 3, 6, 12, 24 and 36), `months_active` and `ltv` (each `{months,
expected, low, high}` for 12, 24 and 36 months; `ltv` is `null` with no
revenue to price a month by). A cohort of fewer than 30 customers
(`settings.min_customers`) has `few_customers` `true` and its three
projections `null`: what it did is shown, and a curve fitted to a handful
of customers would say more about the handful than about the cohort. A
source row carries `customers`, `cohorts`, `few_customers` (`true` under 30
customers: its own curve is mostly the account's), its
`revenue_first_month` and `revenue_per_active_month` and the same three
projections.

`total` is the whole account whatever `by` is: `customers`, `cohorts`,
`maturing_months`, `settled_through`, `refunded_customers`,
`revenue_first_month`, `revenue_per_active_month`, `other_currency_events`, `curve` (per month:
`observed` retention across the cohorts that reached it, how many did,
`fitted`, `low`, `high`), `months_active`, `ltv`, `spread` (the lowest and
highest cohort among those with three or more months and 30 or more
customers, when at least three have), `recent` (the three newest of those),
and `trend`: whether newer
cohorts keep customers better, worse or the same (`direction` `better`,
`worse` or `flat`), compared at one `month` chosen before the result is
seen: month 3 when five or more cohorts reached it, else month 1. No other
month is tried after a `flat` answer, since trying several and keeping the
clearest finds a change between identical cohorts far more often. The test
is a random-effects regression of that month's retention on cohort month
(each cohort weighted by its binomial variance plus the spread between
cohorts), on Student's t with cohorts less 2 `degrees_of_freedom`; it is
`better` or `worse` when the two-sided `p_value` is below 0.05. In seeded
simulations of identical cohorts, with and without seasonal swings, it
said `better` or `worse` in at most 5% of runs; the price is that a small
real change over few cohorts often reads `flat`. Only cohorts of 30 or more
customers are compared, and `trend` is
`null` until four of them reach month 1; when more cohorts than that have
reached it but too few have 30 customers, `problems` says so. `older_cohorts` and
`newer_cohorts` list the cohorts of the oldest and newest third it compares,
and `older_retention` and `newer_retention` are theirs. `problems` says why a part is missing: no first payment in
the window, every cohort only in its first month or still maturing, no revenue in the
account's currency (months active come without a lifetime value), or too
few customers to compare newer cohorts with older ones. The
answer also echoes `by`, `currency`, `window` (the first and last cohort and
the unix range read) and `settings`.

```bash
p202 ltv curves                                   # by cohort, 24 months
p202 ltv curves --gross-margin-pct 80 --months 36   # gross profit, not revenue
p202 ltv curves --by campaign --limit 20
```

The app shows the same at Analyze › Cohort curves.

## Revenue from another system: `POST /ltv/revenue`

```json
{"customer_ref": "CUST-77", "amount": 49.00, "idempotency_key": "ORD-1001",
 "external_ref": "ORD-1001", "items": [{"sku": "PRO-1", "name": "Pro plan", "quantity": 1, "unit_price": 49}]}
```

| Field | |
|---|---|
| `amount` | Required, a number |
| `event_type` | `purchase` (default), `one_time`, `refund`, `chargeback` or `adjustment`. Renewals go through subscriptions |
| `currency` | The account's (the default); any other is a `422` |
| `occurred_at` | Unix seconds (default now) |
| `idempotency_key` | Your id for the event: the same request again records nothing and answers `200` with the first event and `"duplicate": true`; a different request under it is a `422` |
| `external_ref`, `transaction_id` | Your references, kept on the event |
| `items` | Line items, read as a conversion's are ([Nested objects](10-conversions.md#nested-objects)) |
| the customer keys | Required; see [Naming the customer](#naming-the-customer) |

A refund or chargeback is sent positive and stored negative. A negative
`purchase` or `one_time` is a `422`: negative money is a refund, chargeback
or adjustment (a negative purchase would count an order while draining
revenue). `201` with `{event_id, customer_id, duplicate: false}`. A customer
created for a write that is then refused (a bad line item) is rolled back
with it.

The same `idempotency_key` again is a replay only when it is the same
request: `200` with the first event and `duplicate: true`, nothing written.
A different request under the key is a `422` naming `idempotency_key`, whose
message lists what differs (`amount recorded 10.00000, sent 99.50000`), and
nothing is written; it used to answer `200 duplicate` with the first event,
so a second charge sent under the first one's key was dropped without a
word. Compared with what the event recorded:

- always, a left-out field standing for its default: `event_type`
  (`purchase`), `amount` (as the ledger stores it, so `"10.000"` is `10`),
  the customer (by `customer_id` or by `customer_ref`, merges followed),
  `items` (none), `external_ref` and `transaction_id` (none);
- only when sent: `currency` and `occurred_at`, whose absence means the
  account's currency and now, which a retry cannot be held to;
- never: `customer_crm`, which only describes a customer the write creates,
  and a line item's catalog `price`.

The same holds for two requests racing on one key: the one that loses is
answered with the winner's event only if it sent the winner's request.

```bash
p202 ltv revenue record --customer-ref CUST-77 --amount 49.00 --idempotency-key ORD-1001 \
    --item '{"sku":"PRO-1","quantity":1,"unit_price":49}'
p202 ltv revenue record --customer-id 42 --amount 49 --event-type refund --idempotency-key ORD-1001-R
```

## Subscriptions

`POST /ltv/subscriptions` creates or updates a subscription keyed by
`external_sub_id`, your billing system's id; sending it again updates it
(and may move it to another customer). MRR is `amount` normalized to a month
(a trial carries none).

| Field | |
|---|---|
| `external_sub_id` | Required, at most 191 characters |
| `amount` | **Required**: what one billing period charges, 0 to 999999999.99999 (0 for a free plan). The upsert replaces the row, so an update without it stored 0 and took the subscription's MRR with it |
| `billing_interval` | `day`, `week`, `month` (default) or `year`; `billing_interval_count` intervals per charge (default 1; 3 with `month` is quarterly) |
| `status` | `trialing`, `active` (default), `past_due`, `paused` or `canceled` |
| `plan_name`, `currency`, `grace_days` | `grace_days`: days past the period end before it is past due |
| `started_at`, `current_period_start`, `current_period_end` | Unix seconds; the period end must be after its start. A trial's period end is the trial's end, a pause's the date it ends ([Trials and pauses](#trials-and-pauses)) |
| the customer keys | Required |

It answers `201` with the subscription's and its customer's ids:
`{"data": {"subscription_id": 7, "customer_id": 42, "subscriptionId": 7, "customerId": 42}}`.
**Deprecated:** `subscriptionId` and `customerId` are answered beside the
snake_case keys through 1.9.84 and removed in 1.9.85. Read `subscription_id`
and `customer_id`.

`POST /ltv/subscriptions/{external_sub_id}/events` records what happened to
it: `event_type` `renewal` (adds a renewal to the ledger — `amount`, or the
subscription's own — extends the paid-through period to
`current_period_end` or one interval on, and reactivates it), `refund`
(negative revenue) or `cancel` (no money moves). `transaction_id` or
`idempotency_key` makes a retried renewal or refund a replay, answered with
`"changed": false`. The key (the `idempotency_key`, else the
`transaction_id`) replays only the event it recorded: another `amount`,
`occurred_at` or `currency`, or another `transaction_id` under an
`idempotency_key`, is a `422` naming the field the key came from, and
records nothing. Left out, the amount, time and currency are not compared
(they mean the subscription's amount, now and the account's currency). An
unknown subscription is a `404`. Percent-encode an id that holds a
character a path escapes.

```bash
p202 ltv subscription upsert --external-sub-id sub_123 --customer-ref CUST-77 --amount 29 --interval month
p202 ltv subscription event sub_123 --type renewal --transaction-id ch_889
p202 ltv subscription event sub_123 --type cancel
```

### When a subscription stops renewing

A subscription no renewal reaches lapses on its own: once its
`current_period_end` and `grace_days` (3 by default) are over it is
`past_due`, and 30 days after that `canceled`. A renewal before then makes it
`active` again. The cron job's hourly run (`202-cronjobs/index.php`, which
every default install schedules) makes the change, so a status is at most an
hour late, and the customer's cached `mrr` and `active_subscription_count`
change with it.

- `GET /ltv/mrr` counts only `active` subscriptions, so a lapsed one leaves
  MRR at `past_due`. Monthly churn is the subscriptions canceled in the last
  90 days over those active plus those canceled: a lapsed subscription's
  `canceled_at` is the time the rule canceled it (period end + grace + 30
  days), not the time the cron got to it.
- Before 1.9.79 no default install ran this, so a subscription that stopped
  renewing stayed `active` and counted in MRR. The first runs after the
  upgrade move them, oldest first, in batches of 500 for up to 20 seconds an
  hour (30,000 took 3 seconds on a test install, so only a very large
  backlog takes more than one run). One that lapsed long ago goes straight to `canceled`, dated when it
  would have been canceled, so it counts in churn only if that falls in the
  last 90 days.
- Each change queues a `subscription.changed` webhook event, as the API's
  change of that status does: `past_due` with `action` `upsert` (the API
  reaches `past_due` only through `POST /ltv/subscriptions`), `canceled` with
  `action` `cancel` (the cancel event). It is queued in the same transaction
  as the change, and only for a change that took effect in the last 7 days,
  the time the sender keeps an unsent delivery: the first run after the
  upgrade announces the last week's lapses, not every subscription that
  lapsed since it was recorded (on a test install with 30,000 lapsed over
  two years, 561 events, where announcing all would have queued 30,000 for
  each webhook, hours of sending ahead of every live event). The run's line
  says how many it did not announce.
- The customer rollups (`order_count`, `total_revenue`, `refunded_amount`,
  `mrr`, `active_subscription_count`) are also recomputed from the ledger
  once a day, for the customers active in the last 48 hours, in case a write
  left one out of step; the same daily run rebuilds the next-offer
  transitions, attaches customers to companies by their company name and
  removes expired personalization tokens.
- `202-cronjobs/ltv_maintenance.php` runs all of it at once: `--full`
  recomputes every customer's rollups, `--budget=N` sets how many seconds it
  keeps going (300 by default), `--batch-size=N` how many rows a statement
  takes (500). It and the cron take one database lock, so they never run at
  once; a copy started while the other runs says so and exits.

#### Trials and pauses

A `trialing` or `paused` subscription lapses by the same rule, from its own
`current_period_end`:

- **A trial** ends at its `current_period_end`, and the renewal that reaches
  it is its first charge. A trial no renewal reaches by its period end and
  `grace_days` is `past_due` (its first charge is owed and unpaid), and
  `canceled` 30 days after that. It never becomes `active` on its own: that
  would count in MRR a subscription that has paid nothing. Its `mrr` stays 0
  until a renewal or an upsert sets it.
- **A pause** ends at its `current_period_end`: send the date the pause ends
  (Chargebee's `resume_date`, Stripe's `pause_collection.resumes_at`) as
  `current_period_end`, and send it again when the pause is extended. A
  pause still `paused` once that date and `grace_days` are over resumes into
  the state its unpaid period then has: `past_due`, and `canceled` 30 days
  after that. It is not made `active`, for the same reason. For a pause with
  no end date (Stripe's `paused` status), send as `current_period_end` the
  date to hold it until (at most 2106-02-07); otherwise it lapses from the
  period end it has.
- A renewal (`POST /ltv/subscriptions/{external_sub_id}/events`) or an
  upsert from the billing system always decides: the sweep locks each row
  and moves it only if it still has the status it read and is still
  lapsed, so a trial converted or a pause extended while it ran is left as
  sent, and a lapsed one that is renewed or upserted later takes what it is
  sent.
- `GET /ltv/mrr` then counts a lapsed trial or pause under `past_due` (and
  later `canceled`), no longer under `trialing` or `paused`; it was never in
  MRR. A trial or pause canceled this way counts in monthly churn as any
  cancel does, dated period end + grace + 30 days.
- The times are instants: a period end is a Unix time and a grace day is
  86,400 seconds, so the account's time zone does not move when a
  subscription lapses.

## Customers

| Method | Path | |
|---|---|---|
| `POST` | `/ltv/customers` | Find the customer by `customer_id`, or by `customer_ref` (+ `customer_ref_type`), creating it when no customer holds the reference; then apply the record fields |
| `PATCH` | `/ltv/customers/{id}` | Change the record fields of the customer the path names |
| `POST` | `/ltv/customers/{id}/merge` | `{"source_customer_id": N}`: move the source's aliases, revenue, subscriptions and field values onto `{id}` and retire the source. Not reversible |
| `POST` | `/ltv/customers/{id}/aliases` | `{"type", "value"}`: another identifier that resolves to the customer. One already mapped to another customer is a `422` pointing at merge |
| `DELETE` | `/ltv/customers/{id}/aliases/{aliasId}` | Remove one identifier; the customer and its revenue stay |
| `DELETE` | `/ltv/customers/{id}` | **Erase** (GDPR): CRM fields, aliases (and their identity-graph signals) and field values go, the reference becomes `erased:<id>`; the customer row, its revenue and its subscriptions stay, so totals do not change. Not reversible; `?dry_run=1` shows what goes and what stays |
| `POST` | `/ltv/customers/{id}/next-offer/impression` | Record that you delivered the next offer through a channel the tracker cannot see; `campaign_id` (default: the current recommendation; a `422` when there is none) |
| `POST` | `/ltv/events` | An engagement event (`event`, `value` a number, `occurred_at`) on a customer named by the customer keys; it pays nothing |

The record fields are the CRM fields above, `aliases` (a list of `{type,
value}`) and `custom_fields` (an object keyed by your field keys; a key with
no field definition is a `422` — define it first with `POST /ltv/fields`).
Each CRM field is a string at most as long as its column (`country` is a
two-letter code; `email` must be an address); `null` or `""` clears it.
`PATCH` refuses `customer_id`, `customer_ref` and `customer_ref_type`: the
path names the customer, and another reference is an alias. Every write
answers with the customer in full.

```bash
p202 ltv customer upsert --customer-ref CUST-77 --email ada@example.com --first-name Ada --field plan=pro
p202 ltv customer update 42 --phone "" --alias esp_id=K-991
p202 ltv customer merge 42 --from 57 --force
p202 ltv customer erase 42 --dry-run
p202 ltv customer alias add 42 --type merchant_id --value M-77
```

## Catalog, fields, companies

| Method | Path | |
|---|---|---|
| `POST` | `/ltv/products` | Create or update a product keyed by `external_product_id`, or by `sku` when there is none (stored as `sku:<sku>`); `name`, `price` (0 or more) |
| `PATCH` | `/ltv/products/{id}` | `name` (not blank), `sku` and `price` (`null`/`""` clears either); the key does not change. Past line items keep the name they sold under |
| `DELETE` | `/ltv/products/{id}` | Refused (`409`, with the count) while an order line item names the product |
| `POST` | `/ltv/fields` | `field_key` (1–64 of `a-z`, `0-9`, `_`; fixed), `field_type` (`text`, `number`, `date`, `boolean`, `select`, `email`, `url`; fixed), `label`, `options` (a `select` field's choices, refused on any other), `is_required` (a flag), `sort_order` |
| `PATCH` | `/ltv/fields/{id}` | `label`, `options`, `is_required`, `sort_order`; `field_key` and `field_type` are refused. Answers with every field |
| `DELETE` | `/ltv/fields/{id}` | The field and every customer's value for it |
| `POST` | `/ltv/companies` | `name` (required, unique), `domain` (customers with that email domain join automatically); a duplicate is a `409` |
| `PATCH` | `/ltv/companies/{id}`, `POST /ltv/companies/{id}/merge`, `DELETE /ltv/companies/{id}` | Rename or change the domain; merge `source_company_id` in; delete one with no customers (one with customers is merged instead) |

A customer whose `company` was stored before that company existed is attached
to it by the LTV maintenance job (`202-cronjobs/ltv_maintenance.php`), which
creates the company if it has to. A `company` of nothing but spaces (tabs,
no-break or ideographic spaces) names no company: the job stores it as `""`,
as clearing it would, and the customer's email domain does not attach it.
Either is a change to the customer, and its `updated_at` is when the job made it.

A rename (`name`) rewrites the `company` of every customer attached, and a
merge moves the source's customers to the surviving company; each queues
`customer.updated` for every customer whose `company` it changed (a rename
that changes only `domain`, or a customer already spelled the new way, sends
none). The job's attach, its blank-name clear and its repair of a `company`
that drifted from its company's name queue it too, but only for customers
last written in the last 7 days, the time a delivery is kept trying: like
the sweep's `subscription.changed`, a subscriber is not sent a backlog of
old records the first time the job runs after an upgrade.

```bash
p202 ltv product upsert --sku PRO-1 --name "Pro plan" --price 49
p202 ltv fields create --key plan --type select --option free --option pro
p202 ltv fields update 3 --required=false
p202 ltv company create --name Acme --domain acme.com
```

## Webhooks

`POST /ltv/webhooks` registers an https endpoint (`url`, on port 443 or
8443) for signed events. The response holds the webhook's `secret` once (a
`whsec_` secret); it is never shown again, and
[rotating it](#rotating-a-webhooks-secret) gives a new one. Each delivery is
retried for about three days and failed after 21 attempts, which marks the
webhook dead until it is revived ([A dead webhook](#a-dead-webhook)).

### Verifying a delivery

Deliveries are signed the [Standard Webhooks](https://www.standardwebhooks.com/)
way, so a receiver verifies one with that project's library (or Svix's) and
the secret:

| Header | Value |
|---|---|
| `webhook-id` | The event's message id (`msg_…`): the same on every retry, and for every webhook of the account the event went to. De-duplicate by it |
| `webhook-timestamp` | When this attempt was sent, Unix seconds. A library refuses one more than 5 minutes from its clock, which stops a captured request being replayed |
| `webhook-signature` | `v1,` and the base64 HMAC-SHA256 of `<webhook-id>.<webhook-timestamp>.<body>`. Two, space-separated, while a rotation's overlap runs; either verifying is enough |

The HMAC key is the secret after `whsec_`, base64-decoded. A webhook created
before 1.9.80 has a hex secret, which is used as its own bytes: give a
library `whsec_` followed by the base64 of the secret
(`"whsec_" + base64(secret)`), or rotate it for a `whsec_` one.

The body is the envelope

```json
{"type": "revenue.recorded.v1", "timestamp": "2026-11-25T14:03:07Z", "data": {…},
 "id": "msg_…", "event": "revenue.recorded", "occurred_at": 1795615387}
```

`type` is the event's name and the version of its `data`: a change to
`data` that a receiver could misread takes a new version. `timestamp` is
when the event was queued (ISO 8601, UTC), and `id` is the `webhook-id`.

Through 1.9.82 each delivery also carries the headers it carried before
1.9.80: `X-P202-Signature: sha256=<hex HMAC-SHA256 of the body alone, keyed
by the secret's text>`, `X-P202-Event` and `X-P202-Delivery` (one id per
webhook and event), and the body keeps `event` and `occurred_at`. **1.9.83
stops sending them**: move a receiver that checks `X-P202-Signature` to
`webhook-signature` before then. `X-P202-Signature` carries no timestamp,
so a captured delivery verifies whenever it is replayed.

### Rotating a webhook's secret

`POST /ltv/webhooks/{id}/rotate-secret` gives the webhook a new `whsec_`
secret, in the answer once. For `overlap_hours` (default 24, 0 to 168) each
delivery is signed by the old secret too, so the receiver can change over
without one failing; `0` stops the old one at once, and a second rotation
inside an overlap stops the secret it replaced. `previous_secret_expires_at`
says when the old one stops. `X-P202-Signature` uses the new secret from the
start. The Landing Page Optimizer's webhook is refused (a `422` naming
`webhook_id`): the optimizer holds its secret, and connecting it again
gives a new one. The LTV Settings tab's Rotate secret button does the same
with the 24-hour overlap, and is not shown on the optimizer's webhook.

```bash
p202 ltv webhooks rotate-secret 3 --overlap-hours 48
```

The URL is held to the export webhooks' rules
([13-attribution.md](13-attribution.md#exports)): spelled plainly (no user
name, fragment or backslash), and never a private, loopback, link-local
(where cloud metadata answers) or other non-public address, in any
spelling. An IPv4 address carried in IPv6 (`::ffff:169.254.169.254`,
`64:ff9b::a9fe:a9fe`) is judged as that address, and the metadata endpoints
(`168.63.129.16` among them) are refused by name. Saving refuses what shows
without a lookup (a `422` on `url`); each delivery is checked again when it
is sent, every address the host resolves to with it, and goes only to the
address that passed, with no proxy and no redirects; a refused one is
logged `blocked: …` and nothing is sent. A receiver on the operator's own
network is admitted by `P202_WEBHOOK_ALLOW_NETWORKS` in `202-config.php`, the
export webhooks' setting; link-local and metadata addresses never are.

`alert.conversions_stopped`, `alert.spend_without_conversions`,
`alert.postback_refusals_spiked`, `alert.click_ids_missing`,
`alert.link_down` and `alert.link_changed` are the money-loss alerts (Account ›
Personal settings › Money-loss alerts). The cron job's hourly run queues
them for webhooks subscribed to them, or to every event, unless the account
turned the alerts or their webhook channel off. All carry `{alert,
campaign_id, campaign_name, message, url, incident}`; `incident` names the
problem, the same in every delivery about it, and `url` is the page of this
install that shows the problem (the Inbound Log, the campaign, or Check
Links), `null`
when the run does not know the install's address.
`alert.test` is the settings card's "Send a test alert": it goes to every
webhook subscribed to any of these alerts (or to every event), carries
`test: 1` and `campaign_id` 0, and reports no problem.
`conversions_stopped` adds `last_conversion_at`,
`seconds_without_conversion`, `usual_gap_seconds` (between converting
hours), `clicks_since_last_conversion`, `usual_clicks_per_converting_hour`,
`conversions_last_7_days`, `converting_hours_last_7_days` and
`gap_multiple`. Uploaded conversions are not counted in these.
`spend_without_conversions` adds `day`, `timezone`, `cost_today`,
`daily_cost_cap`, `currency` and `clicks_today`.
`postback_refusals_spiked` is about the account, not a campaign
(`campaign_id` 0, `campaign_name` `all campaigns`), and adds
`refused_last_hour`, `usual_refused_per_hour`, `baseline_hours`,
`top_refusals` (a JSON object of the hour's most frequent refusal outcomes
and their counts) and `inbound_log_kept_per_account`.
`click_ids_missing` is about the account too, and adds `recent_hours` (6,
the most recent hours tested), `baseline_days` (7, the days before compared
at the same hours) and `sources`: a JSON list with one object per traffic
source and ad platform whose click IDs stopped, carrying `ppc_network_id`,
`traffic_source`, `platform`, `click_ids` (the parameters that platform
adds), `hours` (the last hours the drop was found in), `clicks` and
`clicks_with_id` (in those hours), `share_with_id` and `usual_share_with_id`
(shares from 0 to 1; the usual one is the median of the days before at the
same hours), `p_value` (the exact binomial chance of so few clicks with the
ID at half the usual share) and `since` (the Unix time of the hour the
incident opened). It is sent once per incident, not once a day.
`link_down` and `link_changed` are about the account too, and add `links`: a
JSON list with one object per link, at most 50, carrying `kind` (`offer`,
`landing_page`, `redirector_default` or `redirector_rule`), `id`,
`url_number` (1 to 5, for an offer that rotates), `campaign_id` (0 for
none), `name`, `problem` (what the check found, in words) and `since` (Unix
time). `link_down` also has `links_down` and `rules_switched_off`;
`link_changed` has `links_changed`. See [Money-loss alerts](../features/money-loss-alerts.md).

`subscription.changed` carries `{subscription_id, customer_id, action, status,
previous_status}`. `action` is `upsert`, `renewal`, `cancel` or `refund` for a
write through the API, and `upsert` (to `past_due`) or `cancel` when the hourly
sweep moves a subscription that stopped renewing, a trial no first charge
reached, or a pause past its end (see [When a subscription stops
renewing](#when-a-subscription-stops-renewing)). `status` is what this change
left the subscription at and `previous_status` what it was before, each
`trialing`, `active`, `past_due`, `paused` or `canceled`. They are equal when
the change was not to the status (a refund, a renewal of an active
subscription, a new amount), and `previous_status` is `null` when the change
created the subscription:

```json
{"subscription_id": 91, "customer_id": 42, "action": "upsert", "status": "past_due", "previous_status": "active"}
```

Deliveries can arrive out of order. Read the subscription for its status now.

`events` is a list of the events this install sends — `customer.updated`,
`revenue.recorded`, `subscription.changed`, `conversion.recorded`,
`engagement.recorded`, `alert.conversions_stopped`,
`alert.spend_without_conversions`, `alert.postback_refusals_spiked`,
`alert.click_ids_missing`, `alert.link_down`, `alert.link_changed`, `alert.test` — or `["*"]` alone, which also takes the events later
versions add. Left out (or `[]`) it is every event this version sends. Any
other name is a `422` naming it by position (`events.0`) with the list: a
misspelled `revenue.recoded` used to make a webhook that received nothing,
answered `201`. A lone string is refused too (it was read as no list, and
subscribed the hook to every event).

`GET /ltv/webhooks/{id}/deliveries` is the delivery log, newest first:
`limit` 1–100 (default 25), `status` `pending`, `delivered` or `failed`,
each with its attempts, next retry, last HTTP status and the last response
or error (`curl: …` when the request failed, `blocked: …` when the address
was refused at sending, `expired: …` and `held: …` below). An unknown
webhook is a `404`, never an empty log.

### How deliveries are sent

A write queues its event in its own transaction, so an event is queued if and
only if its write is kept; the cron job sends it. The minutely
`202-cronjobs/index.php` — the one job the installer's cron line,
`install.sh`, both Docker cron services and AutoCron run — sends what is
due after its other work, each webhook's oldest first, for up to 15 seconds a
run (longer, up to 50, while it meets receivers that hang).
Nothing else needs scheduling. `202-cronjobs/ltv_webhooks.php` is the same
run on its own (`--budget=N` seconds, 50 by default), for a deployment that
runs workers separately (`docker-compose.coolify.yaml`'s worker service
does); the two take one database lock, and each delivery is claimed before
it is sent, so a delivery is never sent by two runs.

- A failure is retried after 1 minute, then 2, 4, 8 and so on up to 6 hours
  between attempts, each wait shortened at random by up to a fifth; the 21st
  failed attempt, about three days after the first, fails the delivery and
  marks the webhook dead; so does four days in which every send to it failed. The log holds the last attempt's answer.
- A `Retry-After` header (seconds or a date) is honoured, up to 6 hours: the
  delivery waits at least that long, and the webhook's other deliveries wait
  for the next run.
- A `410 Gone` fails the delivery at once and switches the webhook off
  (`disabled`): its events are held, as [a dead webhook](#a-dead-webhook)'s are,
  until it is revived.
- Webhooks take turns, so one that is down holds up no other: those whose last
  send went through come first, one whose receiver takes 2 seconds or more to
  fail comes last, and one of those is tried every run. A webhook that failed
  slowly, or 20 times running, is not tried again in that run; its other
  deliveries wait, untried, for the next one.
- A delivery still unsent 7 days after it was queued is not sent: it is
  `failed` with 0 attempts and `expired: still unsent 7 days after it was
  queued, so it was not sent` as its last response. Before 1.9.79 no
  default install ran the sender, so every delivery stayed queued: after the
  upgrade a webhook is sent the events of the last 7 days that were waiting,
  oldest first, and the older ones expire unsent.
- A delivery is sent at least once: one whose outcome could not be recorded
  (the database went away mid-run) is sent again 5 minutes later.
  `webhook-id` and `X-P202-Delivery` are the same each time, a replay
  included; de-duplicate by either.

### A dead webhook

The 21st failed attempt of one delivery, about three days of retries, marks its
webhook `dead`, as do four days without one that went through; a `410` marks it
`disabled`. Nothing is sent to either. Its events are still queued and then
held: each is `failed` with the attempts it had and `held: its webhook is dead,
so it was not sent; …` (`is switched off`) as its last response, never tried.
`GET /ltv/webhooks` says why it is off in `status_reason`.

`PUT /ltv/webhooks/{id}` with `{"status": "active"}` revives it (LTV
Settings has a Revive button on its row; `p202 ltv webhooks
revive <id>`; `bin/p202 ltv:webhook:revive <id>`):

- It keeps its id, URL and secret, so a receiver checks the signature as
  before, and the Landing Page Optimizer's pairing webhook goes on with no
  pairing again.
- By default every delivery of it that was not delivered and was queued, or
  sent again, in the last 7 days is sent: the one that failed 21 times and the ones held
  while it was off are sent again, and the ones still pending (queued
  since the last cron run, or waiting out a retry's backoff when it died)
  are sent too. They go oldest first on the next cron run, each with its
  own `X-P202-Delivery`, so a receiver that took one without answering 2xx
  sees the same delivery again. The attempts of the pending
  ones start again from 0, so the next failure does not mark it dead at
  once. A delivered one is never sent again, and older ones stay `failed`,
  the 7 days of [How deliveries are sent](#how-deliveries-are-sent).
- `"requeue": false` revives it for new events only: the deliveries still
  pending are held too, `failed` with the attempts they had and `held: its
  webhook was revived for new events only, …` as their last response, and
  only events queued after the revival are sent.
- A revival waits for a cron run that is sending (up to 20 seconds), so it
  never changes a delivery a run is in the middle of; one that has not
  ended by then is a `409`, and nothing changed.
- The answer is the webhook (never its secret) with `revived`, `requeued`
  (how many are sent again), `attempts_reset` and `held` (how many pending
  ones `"requeue": false` set aside). An active webhook is left as it is
  (`revived: false`). Any other `status` is a `422`: the server alone marks
  a webhook dead or disabled, and `DELETE` removes one.

An [extension](../features/extensions.md)'s webhook is listed with its
`extension_id`. A `410` marks it `dead`, and it is revived as any other. It is
`disabled` only while its extension is quarantined: no events are queued for
it, and it starts again once the extension is updated to a version that works
here, so reviving it then is refused. It is changed and removed with its
extension, never by `rotate-secret` or `DELETE`.

Fix the receiver before reviving: a webhook whose next delivery fails 21
times dies again.

```bash
p202 ltv webhooks create --url https://hooks.example.com/p202 --events revenue.recorded,subscription.changed
p202 ltv webhooks deliveries 3 --status failed
p202 ltv webhooks revive 3
p202 ltv webhooks revive 3 --requeue=false
p202 ltv webhooks delete 3 --dry-run
```

`POST /ltv/integrations` records an inbound integration: `provider`
(lowercase `a-z`, `0-9`, `-`, `_`), `name`, and `config` — the provider's
own settings, a JSON object stored as sent (a list is a `422`).

## Refusals an agent meets

| Answer | Means | Next step |
|---|---|---|
| `422` `customer_ref`: "Identify the customer this revenue belongs to" | A revenue, subscription or engagement write named no customer | Send `customer_ref` (your id) or `customer_id` (`p202 ltv customers`) |
| `422` `items` on `POST /conversions` | The conversion's line items found no customer (none named, the click linked to none) | Send `customer_ref` or `customer_id` with the conversion |
| `422` `items.0.qty`, `aliases.0.tpye`, `customer_crm.frist_name` | A key the nested object does not take | Use a key from the list in the message |
| `422` `amount`: "is required: what one billing period charges" | A subscription upsert without its amount | Send the amount (0 for a free plan) |
| `422` `started_at`: "a unix time in seconds" | A date where a time is read | Send unix seconds |
| `422` `period`, `sort`, `limit`, `cf.<key>` | A read parameter off its list or range | Use a listed value |
| `422` `events.0` on a webhook | An event this install never sends | One of the five names, or `*` |
| `422` `status` on `PUT /ltv/webhooks/{id}` | Anything but `"active"` | Send `{"status": "active"}` to revive it; `DELETE` removes one |
| `422` `is_required` | A flag that is not one | `true` or `false` |
| `422` `staged` | An LTV write other than a merge sent with `?staged=1` | Send it without |
| `422` `amount`: "Must not be negative for purchase" | A negative `purchase` or `one_time` | Send it as `refund`/`chargeback` (positive amount) or `adjustment` |
| `422` `custom_fields.<key>` | A custom field with no definition, a value of the wrong type, or a required one left out | `p202 ltv fields list`; define it first with `POST /ltv/fields` |
| `422` `customer_ref` / `customer_ref_type` | Not a string, a malformed email digest, or a type off the list | Your id as a string; a type from the list |
| `422` `source_customer_id` / `source_company_id` | Merging a record into itself, or a source the account does not have | Pick the other record (`p202 ltv customers`, `p202 ltv companies`) |
| `422` `idempotency_key` | A reserved prefix (`void:`, `sub:`, …) | Your own id for the event |
| `422` `idempotency_key` (or `transaction_id` on a subscription event): "Already used for … with a different amount" | The key recorded a different request; the message lists what differs. Nothing was written | A retry sends exactly the first request; a different event gets its own key |
| `404` | A customer, subscription, product, field, webhook or company of another account, or none | List them first (`p202 ltv customers`, `subscriptions`, `products`, …) |
| `409` | A product an order line item names; a company name or domain in use; a company with customers attached (it was a `422`); a merge another request changed first; a revival while a cron run was still sending webhook deliveries | Leave the product; merge the companies, or pick another name; retry the merge or the revival |

## Offer pools

Use **Setup → Offer Pools** when one account runs several businesses. A customer keeps one profile and one lifetime value. Each business gets a separate list of offers. The customer profile shows a decision for each matching business, with alternatives and exclusion reasons. An unscoped sender gets no recommendation when the customer matches several pools or none.

### Set up two businesses

1. Add a pool for each business. Choose a stable key such as `studio` or `shop`. The key identifies the source in API calls and delivery history.
2. Choose campaigns and products. Automatic membership also matches campaign category IDs, exact campaign URL hostnames, and linked product SKUs or plan names. A campaign can belong to several pools. A subdomain needs its own entry. Use the exact case of SKUs and plan names.
3. Connect each campaign to what it sells under **Campaign rules**. A product, plan or SKU match can establish ownership even when the payment has no attributed click. A campaign marked **Context only** can establish the business without being promoted.
4. For an upgrade or downgrade, select every item the customer must already own. An active subscription or a purchase qualifies. A trial does not qualify for an upgrade. Matching purchases, lifetime plans, active subscriptions and trials prevent repeat pitches. Matching refunds, chargebacks, cancellations, paused plans and past-due plans suppress the affected item. An unattributed payment with no identifiable product, plan or campaign cannot establish ownership.
5. Leave **Allow offers from** empty for isolation. If Studio allows Shop, Studio can now recommend Shop offers. Shop cannot recommend Studio offers unless separately allowed. A third business connected to Shop stays separate. **Never recommend** overrides membership.
6. Enter a customer ID and preview the draft. Inspect the winner and expand the other eligible or excluded campaigns. Save when ready. A paused pool cannot send offers or supply them to another pool.

**Manual** ranks eligible offers by priority, from 100 down to 1. A priority of zero leaves the offer out. **Automatic** ignores priority. It considers recent paid orders, purchase sequences from the source business, estimated margin and customer visits in the last 90 days. **Hybrid** combines the two. A curated offer can win before sales accumulate. Scores are ranking values. Confidence labels describe evidence strength and do not predict a conversion percentage.

When previewing or delivering an offer, automatic and hybrid rankings read purchase sequences from the ledger at the time of selection. They do not wait for a daily refresh. A comparison reads the sequences from the last daily refresh, so after a recent sale it can name a different offer than a preview does. When an offer test checks a delivery, purchases in the assignment second count as outcomes and cannot influence that selection.

The sales window covers 180 days. Tracked goals without a payable sale never count as purchases. Itemized orders can supply evidence for a linked product or exact SKU when campaign sales are unavailable. The value adjustment uses net sales per order and the configured margin. Refunds and linked reversals offset payments by the same customer in the same known currency. A linked reversal affects campaign sales only when its original sale also falls within the sales window. Unrelated adjustments are ignored. Two orders with missing currency codes cannot offset each other. A customer with a positive balance in any currency counts once. When eligible offers have different, mixed or missing currencies, the ranking skips monetary adjustments for all of them. In that case both `why.estimated_profit` and `why.currency` are null. With no evidence or qualifying priority the result is empty.

A pool caps deliveries per customer and campaign across the API and landing pages. The default is three deliveries in a rolling 21 days. Set the limit to zero to disable this cap. Viewing the customer profile or previewing a policy records nothing. A landing page using `rec:next_offer` needs a tracked click and a matching browser origin. Sealed replays cannot introduce a new offer or log another impression.

### Manage the policy through v3

Both Setup and campaign-data permission are required. Read and preview use `ltv:read`. Publication uses `ltv:write`. Check `principal.ltv.offer_pools_read` and `principal.ltv.offer_pools_write` on the capabilities endpoint.

| Method | Path | Effect |
| --- | --- | --- |
| GET | `/ltv/offer-pools` | Read `data.revision`, `data.policy` and the catalog of campaigns, categories, products and plans |
| POST | `/ltv/offer-pools/compare` | Compare saved and optional draft `policy` across a page. With `limit` 1–20 (default 10), pass the same draft, `revision` and last `next_after` as `after` until null. Sum the page distributions. A 409 requires a fresh comparison. No impression is logged. |
| POST | `/ltv/offer-pools/preview` | Validate a full `policy` or omit it to use saved settings. Add `customer_id` to simulate and optionally `pool` to select a source |
| PUT | `/ltv/offer-pools` | Publish a complete `policy` and the `revision` read earlier. A stale revision returns 409. Reload and reconcile the changes |
| GET | `/ltv/customers/42/next-offer?pool=studio` | Read one eligible offer or `data: null` |
| POST | `/ltv/customers/42/next-offer/impression` | Send the same `pool` and delivered `campaign_id` once. An ineligible offer returns 422 |

The comparison counts a customer as `changed` when the campaign ID or source pool ID differs, including a pool change when neither side offers a campaign. `evidence.visited_campaigns` counts visits to distinct campaigns during the 90-day pool lookback. When the legacy recommender supplies a choice, `evidence.legacy_selection` gives its basis, any applicable lookback and the last engagement time when available.

The cohort API returns 422 if the catalog exceeds 60,000 live campaigns or 16 MiB of combined campaign names and URLs. Draft validation also has a limit of 60,000 categories and 60,000 products. The customer and pool preview can inspect an individual decision.

A customer whose history exceeds 12,000 evidence rows or 2 MiB of evidence text, counted across all of that customer's history reads, returns 422 with the customer's ID. Use a smaller page to inspect earlier customers, or pass that ID as `after` with the same revision to continue without evaluating that customer.

For example, edit the IDs using the account catalog and submit this draft to the preview endpoint.

```json
{
  "customer_id": 42,
  "pool": "studio",
  "policy": {
    "pools": [
      {"id": "studio", "name": "Studio", "mode": "hybrid", "campaigns": [7, 8], "allow": []},
      {"id": "shop", "name": "Shop", "mode": "automatic", "domains": ["shop.example"]}
    ],
    "offers": [
      {"campaign": 7, "kind": "context", "plan": "Starter"},
      {"campaign": 8, "kind": "upgrade", "requires": ["plan:Starter"], "plan": "Team", "priority": 60}
    ]
  }
}
```

Use `campaign:7`, `product:21`, `sku:ABC` or `plan:Starter` in `requires` and `excludes`. The preview returns the normalized policy, revision and a list of decisions with `offer`, `alternatives` and `excluded`. When several pools match, each decision includes the first ten alternatives and exclusions with full counts in `alternatives_total` and `excluded_total`. Preview again with the named `pool` to see its complete lists. The winner always comes from the full set. Publish only the policy and revision. Revision zero means no pool policy has been saved. The first save switches the entire account to pool-based recommendations. Publishing empty `pools` and `offers` arrays disables suggestions. Accounts without a saved policy retain their existing recommendation flow with only positive payable conversions contributing to sales.

## Review a billing export and recover after a timeout

Use `GET /ltv/customers/{id}/ledger?limit=50` for the entire history. Pass
`next_after` as `after` until it is null. An exact, case-sensitive
`transaction_id` filter works across pages. The customer summary keeps its
short recent activity list. The ledger includes individual line items.

Use the same installation and account throughout. Preview, receipts and
ledger reads require campaign data access and `ltv:read`. Applying an approved
batch requires campaign data access and `ltv:write`. Writes are immediate.

Save this example as `billing.json` after replacing the references with your own.

```json
{
  "version": 1,
  "profiles": [{
    "customer_ref": "buyer-71",
    "account_email": "owner@example.com",
    "billing_email": "billing@example.com",
    "signup_at": 1699913600,
    "events": [
      {"event_type":"one_time","transaction_id":"order-71","amount":"50.00","currency":"USD","occurred_at":1700000000},
      {"event_type":"refund","transaction_id":"refund-2","refund_of":"order-71","amount":"12.50","currency":"USD","occurred_at":1700086400}
    ]
  }]
}
```

1. Send `{"export": …}` to `POST /ltv/revenue/reconcile/preview`. Supply an existing customer ID or custom alias. If you give both, they must agree. Contact differences are informational. Signup, earliest payment including proposed payments, and first tracked visit are separate fields. A matched profile's `mrr` is in its `currency`, the account's; MRR in another currency is listed in its `other_currencies` (`currency`, `mrr`). No customer or ad click is created.
2. Check every row before approving `batch_id`. A match already exists. A conflict or hold requires review. Only missing payments and refunds can be recorded. A refund needs its own reference and its original purchase. Enter positive amounts in the account currency with up to five decimal places, and times in Unix seconds. Split large exports at 100 profiles or 500 events, including the payment before its refund across batches.
3. Send `batch_id` and the same `export` to `POST /ltv/revenue/reconcile/apply`. The server rechecks the approval, records payments before refunds and saves a receipt with the rows in the same transaction. A changed first preview returns 409. Preview again before authorizing. Each request processes up to `limit` entries, 1–100, default 50.
4. After a timeout, read `GET /ltv/revenue/receipts/{batch}`. If no receipt exists on the approved account, retry with the same export and ID. Otherwise continue with only `batch_id` until `complete`. Even a complete receipt may have holds. Review these separately. Preview the export again to check outstanding work.

`purchase`, `one_time` and `renewal` are historical payments. They never open or
change a subscription. A refund reduces realized revenue once. For subsequent
deliveries through `/ltv/revenue`, keep the original transaction ID and
payment facts. For a reconciled import, a changed or missing delivery key still
returns the existing event. A conflicting amount, owner or refund reference
is refused. A changed transaction ID cannot identify a retry reliably.
Reconciliation sends no outbound events.

### Fill a missing transaction or payment ID

A payment recorded with only an invoice number is held by reconciliation as a
`possible prior event without a transaction ID`. Give the event its ID and the
next preview matches it.

1. `GET /ltv/revenue/missing-references` lists payments, refunds and
   chargebacks without a `transaction_id`, and refunds, chargebacks and
   negative adjustments without the `external_ref` of the payment they came
   from. Filter by `customer_id` or `source` and follow `next_after`. Events
   are listed even when every total agrees.
2. `GET /ltv/revenue/{id}/references` shows one event and its earlier repairs.
3. `POST /ltv/revenue/{id}/references?dry_run=1` runs every check. Send it
   again without `dry_run` to write.

```json
{
  "transaction_id": "pi_77",
  "customer_id": 42,
  "idempotency_key": "INV-1001",
  "event_type": "purchase",
  "amount": 49.95,
  "currency": "USD",
  "occurred_at": 1764000000,
  "reason": "ID from the June payout export"
}
```

Everything but the reference and `reason` states the event as you read it. If
any of it differs, the request answers 409 and nothing is written. The same
happens when the event already has another reference, or the ID already names
another event. An `external_ref` on a refund must be the `transaction_id` of
one payment by the same customer, in the same currency, with enough left to
refund. Fill the payment first. An event recorded from a conversion takes its
ID from the conversion and is listed with `repairable: false`.

Only the empty reference changes. The amount, payment count, LTV, MRR and
attribution stay as they were and no webhook is sent. Each repair is kept with
what it was checked against and why, and erasing the customer keeps it with
the ledger, so leave names out of `reason`. Sending it again answers `unchanged`. A
provider's retry of the original request, without the ID, still returns the
same event.

A delayed conversion for an imported purchase links to the original ledger
entry when the customer, transaction ID, amount and currency agree. The
original payment date stays in place. A later void removes the order once and
subtracts only the remaining amount after linked refunds, chargebacks and negative adjustments.
A later sale that reuses the transaction ID cannot claim an earlier refund.
If multiple payments already matched when a debit was recorded, review the
ledger before voiding either payment. If a network
reversal follows an imported refund, review it against the receipt before
recording any additional refund. A standalone negative conversion that
reuses an imported refund or payment ID also requires review.
Review a conflicting payment before retrying. A subscription delivery for
a newly imported renewal also requires review. Retrying a previously recorded
subscription event still returns its own receipt.

## Offer tests

> Not available yet. Offer tests wait for a Maxx page that reports which version it showed. Until then the endpoints below answer 404, except the report and the pause. `P202_OPEN_FEATURES=offer-tests` in the environment opens them on one server, for a test.

Suppose a Solo customer can upgrade to Team. Offer pools decide which product the customer can see. Maxx assigns the page. An offer test connects that assignment to approved campaign goals and payments so you can trace a refund back to the page that led to the sale.

Use an account with campaign data and Setup access. Reads require `ltv:read`, `goals:read` and `maxx:read`. Writes also need `ltv:write`. Changing Maxx traffic needs separate Maxx write access. The six measurement actions work through REST, the CLI and local MCP. Hosted MCP does not expose them.

1. Read `GET /ltv/offer-tests?campaign=8`. The campaign selects goals. Tests cover the entire account, newest first, 100 per page. For older approvals, pass `next_after` as `after` on the next request until it is null. Check the account, paired site, live pool revision, offers and goal versions. Choose a product campaign in exactly one business. Keep other businesses in their own pools.
2. Read the experiment config. For campaign 8, use the Maxx goal `{"type":"p202_conversion","params":{"purchase_campaign_id":8}}` and the same attribution window. Set a matching `exact` or `prefix` URL rule, such as `{"type":"exact","value":"https://studio.example/team"}`. Compiled rules can use `pattern` in place of `value`. When both are present they must match. Select a section with a control and alternatives.
3. Send `POST /ltv/offer-tests/preview` with `{"plan": …, "customer_id": 42}`. Omit the customer to review the page alone. This returns a snapshot, an approval digest and whether the link can be published. Review the additional goal IDs and versions in `snapshot.prerequisites`. Publication checks every dependency again. Preview records no delivery.
4. Publish the reviewed page version through Maxx. If publication changed the version or status, preview again. Approve the running snapshot and send `POST /ltv/offer-tests/publish` with `plan` and `approval`. A changed pool, page or goal requires review. Retry with the same approval and complete original plan to read the existing link, even after a pool or page change. A paused link stays paused.

Example plan for a seven-day attribution window and a 90-day observation period, using values from discovery and Maxx.

```json
{
  "account": "replace-with-account-from-discovery",
  "pool": "studio",
  "pool_revision": 1,
  "campaign": 8,
  "site": "p202_abcdefgh1234",
  "experiment": "exp_abcdefgh1234",
  "version": 4,
  "section": "hero",
  "primary": "net_revenue",
  "attribution_hours": 168,
  "observation_days": 90,
  "goals": [
    {"id": 12, "version": 1, "role": "qualification"},
    {"id": 14, "version": 3, "role": "conversion"}
  ]
}
```

All `qualification` goals must be met. An `exclusion` vetoes delivery. The eligibility lookback ends at the signed assignment time and spans the observation period. Consent and subscription status are checked when the receipt arrives. Track `interest`, `progress`, `retention` and `negative` outcomes separately. At least one `conversion` goal is required. Choose `paid_orders` or `net_revenue` before launch. The observation period must cover attribution and can span up to 365 days.

### Connect the page

Install the listener before the Maxx loader. Forward its original signed receipt and the render result to your own authenticated backend. Here `measurementAllowed` reads the site's consent state, and `postToOwnServer` uses its usual session and CSRF checks.

```js
window.addEventListener('p202:offer', ({detail}) => {
  if (measurementAllowed() && detail.receipt) {
    postToOwnServer('/account/offer-shown', {
      receipt: detail.receipt,
      rendered: detail.rendered
    })
  }
})
```

The server checks consent again, identifies the customer from the session and uses its own approval digest. Send `POST /ltv/offer-tests/shown` with `approval`, `customer_id`, `receipt`, `consent` and `rendered`. Keep credentials on the server. Submit promptly. New receipts expire after 15 minutes. If the signed assignment is up to 60 seconds ahead, the server returns 409 with the Unix time to retry the same receipt. It records no impression until then. Keep failed renders in the assigned group to measure delivery problems. A purchase in the assignment second counts as an outcome. Prior ownership and automatic sales ranking use purchases strictly before that second. A retry of the same assignment returns the same decision with `recorded: false`. This call already logs the impression. Skip the standalone next-offer impression call.

### Read the result and stop

Use `GET /ltv/offer-tests/report?approval=…`. Supply `decision` to trace one exposure. Continue with `after` set to `next_after` until null. Each page covers up to 100 decisions and totals only those rows. For a comparison, read the entire approval without a `decision` filter. Check that `recorded_count` is stable across every page, including an empty last page. Count distinct decisions across all pages and require that total to equal `recorded_count`. Restart if the count changes. If any decisions are missing, leave the comparison preliminary. Only combine mature assignments with complete goal coverage and no unattributed results. Combine sums and counts by currency before dividing by the number assigned. A descriptive leader requires complete, mature, comparable data and never changes page traffic.

A tracked goal alone cannot prove payment. The report requires an eligible payment record or a trusted, authenticated purchase with a matching transaction, campaign, customer, visit and time. Multiple mapped goals for one order count once. Unresolved matches remain unattributed. Reference the original order when recording a refund and give the refund its own stable ID. A $40 order with a $10 return nets $30. Returns after day 90 change current net revenue while the example's observation total stays fixed.

Each approval keeps a count of recorded assignments without customer or click identifiers. If retention, erasure or consent removes some assignments from the report, the comparison stays preliminary and has no leader, even when every variant still has traffic.

A negative API or import adjustment can reduce an order’s net revenue when its `external_ref` identifies the sale. A debit after the observation window affects current net revenue only. An ambiguous payment reference leaves the comparison preliminary.

Check each trace’s `unattributed` entries before comparing variants. A conversion goal changed or archived during attribution leaves the report preliminary, even if its replacement records no purchase. A click-relative goal must remain open through the last second of attribution, measured from the latest visit. Each shared conversion goal must have a campaign attachment or account-wide coverage dating back to the exposure. Removing and restoring a link can leave a gap in that evidence. The report then withholds the leader. A linked reversal of a goal payout that differs from the purchase amount also prevents ranking. Reconcile the buyer’s actual refund before drawing conclusions.

Send `POST /ltv/offer-tests/pause` with `approval` to stop new decisions. Check `maxx_action` before pausing the experiment in Maxx. Leave page traffic unchanged if another active mapping uses the same experiment. Read both states back. History stays available for refunds until click retention deletes the visit and its decision. The revenue ledger remains intact. Set click retention longer than the observation period to keep complete cohorts. Start a new reviewed revision to resume.
