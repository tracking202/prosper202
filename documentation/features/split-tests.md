# Split tests

A landing page can show each visitor one of a few variants (a headline, an
offer, a button) and record which one as the click's **C4**. Every report
grouped by C4 then shows each variant's clicks, conversions and revenue side
by side; a conversion counts toward the variant of the click it is credited
to.

## Setting one up

In **Setup › Landing Pages**, edit the page and open **Split test**:

1. List the variants, one a line: a name, then its weight.

   ```
   headline-a 50
   headline-b 50
   ```

   A name is 1 to 50 letters, digits, dots, dashes or underscores, starting
   with a letter or digit; it is what C4 stores. Two names that differ only
   in case are one C4 value, and are refused. A weight is a whole number from
   0 to 1000, and 1 when left out. A visitor gets a variant with a chance in
   proportion to its weight; a weight of 0 keeps the variant listed and shows
   it to no one.
2. Turn on **Run the split test on this page**. A test that is on needs two
   variants and a weight above 0.
3. Leave **Replace a C4 the visit already has** off unless you want the
   variant over a C4 the traffic source's link (or your page's
   `t202Settings.t202C4`) sends. Off, a visit that arrives with a C4 keeps it,
   and its click is not counted toward any variant.

The test is off for every page until you turn it on. It runs on simple and
advanced pages alike, wherever the page loads the landing page script.

## On the page

The landing page script picks the variant as it runs, before the pageview is
sent, and shows it to the page five ways:

| Where | What |
|---|---|
| `window.t202Variant` | The variant's name; `''` when the page runs no test |
| `p202.variant()` | The same, for a script that runs later |
| `<html data-p202-variant="headline-b">` | For CSS: `html[data-p202-variant="headline-b"] .headline-a { display: none; }` |
| The `p202:variant` event on `document` | `event.detail.variant`, sent once, for a listener added before the script runs |
| `dcs.t202DataObj.t202Variant` | An element with `t202attribute="t202Variant"` shows it ([Dynamic content](dynamic-content.md)) |

To keep the page from flashing the wrong variant, load the script in the
page's `<head>` and hide the variants with CSS until the attribute is set.

## The same visitor, next time

The variant is kept in the page site's local storage, under
`p202variant_<lpip>`, so a returning visitor sees the one they saw before.
It is kept only while the visitor consents: `p202.consent(false)`, or
`?p202_consent=0` on the URL, deletes it, and such a visitor gets a variant
for each view without one being kept. A kept variant that the test no longer
shows (renamed, removed, or at weight 0) is replaced with a new pick, and
turning the test off forgets it.

## Reading the results

When the page has a test, **Setup › Landing Pages** shows its verdict as a
sentence above **Split test**, and the results inside it as you edit the
page: a row for each variant with its weight, visitors, conversions,
conversion rate, its chance of really converting best, and its expected loss.
While a call is held (below) the chance and the expected loss show as a dash.
The same answer is `GET /landing-pages/{id}/split-test`,
`p202 landing-page split-test <id>`, and the MCP tool
`landing_page_split_test`. A rotator rule that splits its visitors between two
destinations or more is read the same way: `GET
/rotators/{id}/rules/{ruleId}/split-test`, `p202 rotator split-test
<rotator_id> <rule_id>`, and the MCP tool `rotator_split_test`. A test compares
at most 10 versions, as a landing page's test holds: a rule with more
destinations at a weight above 0 says so in `problems`, and a destination at
weight 0 is listed but not compared.

What it counts:

- A visitor is a click on the page (or that matched the rule) in the window,
  its latest visit. A landing page's variant is the click's C4; a click whose
  C4 names no variant is counted in `clicks_outside_test`, not in any
  variant.
- A landing page's test counts from when its variants or their weights were
  last set (`counted_from`), when the window starts before that: the old
  traffic split at the old weights, and would read as uneven. Turning the
  test off and on, or the C4 setting, does not move it.
- A rotator rule's test counts from when its split was last set
  (`split_set_at`): a change to a weight, a destination, a criterion or
  whether the rule is on, or to where a campaign or landing page it sends to
  sends visitors (a landing page's URL; a campaign's URL, and when it rotates
  its URLs, the others and the switch). Saving any of them with none of these
  changed, renaming the rule or moving it does not move it. Clicks of the second it was saved in are
  left out, since the split before may have sent them. A rule last changed
  before 1.9.82 has no such time (`split_set_at` is null): its window is read
  as asked, and the results may mix visitors that were split another way or
  sent to another address. Until `time_from` names a day, the verdict's
  sentence says so and that a call is not certain, in the split test and the
  price test alike, and `warnings` has `split_time_unknown`. The figures are
  not changed.
- A conversion is a click that converted and kept a sale: one refunded in
  full does not count. With `metric=click_throughs` a landing page's test
  counts the clicks that went on to the offer instead.
- Filtered clicks (bots, repeat visits, the click filter) are left out unless
  `show` says otherwise, as in the reports. The window, the filters and
  `show` are the reports' own.
- Revenue per visitor is compared when a variant earned and the ledger
  verifies a common currency. For mixed or unverified units, the report
  withholds revenue and still compares conversion rates.

How it decides:

- **The chances** come from a model of each variant's conversion rate that
  starts sceptical: most changes to a page move its rate by a few percent,
  a few move it a lot, so before any data the difference between two
  variants is expected to be within about 10% (and, for one test in ten,
  anything). A lucky stretch then reads as luck. Measured over 1,500
  simulated tests whose real differences were spread that way, a stated
  chance of 90% to 95% was right 92 to 93% of the time, and 95% to 99% was
  right 96 to 98% of the time. Where real differences are much smaller than that
  (around 5%), the chances read high: a stated 97% was right about 91% of
  the time.
- **A call** rests on a sequential test built to be read every day: its
  chance of calling a difference that is not there is at most 1 −
  `confidence` however often it is looked at (split over the challengers
  with three variants or more). With variants that convert the same, read
  daily for 90 days, it called one in 1% of tests. The price is visitors:
  it needs about twice what a test read once at the end would need.
- **Flat** is called only when the sequential test's range of the
  difference sits inside half of `mde` either side, and the chance of
  beating the control is between 20% and 80%. A variant likely ahead, even
  by little, is not called flat.

What it says:

| Field | What it means |
|---|---|
| `chance_best` | The chance this variant really converts best, from 40,000 draws of the model, drawn the same way each time, so the same numbers give the same answer |
| `expected_loss` | How much conversion rate, on average, you would give up by picking this variant if it is not really the best, as a share of the control's rate (of all variants' rate while the control has none; none until a variant has converted) |
| `lift`, `lift_low`, `lift_high` | The difference from the control as seen, and the range the model puts it in at the chosen confidence |
| `sequential_p_value`, `sequential_lift_low`, `sequential_lift_high` | The sequential test against the control, and its range of the lift, valid at every look |
| `p_value_holm` | The z-test of each variant against the control, corrected for comparing several at once (Holm), for reference: it is not valid when the test is read every day, and does not decide the call |
| `sample_ratio` | Whether visitors split as the weights say (a chi-square test). A `mismatch` (p below 0.001, over 200 visitors) means something drops or misroutes visitors, so no winner is called until it is fixed |
| `plan.more_days` | About how many more days, at the last 7 days' traffic (the average since the test's first click when it has run less than a week), until each variant has the visitors (`visitors_needed_per_version`) for the sequential test to find the smallest difference worth finding (`mde`, 10% unless set) at 80% power. It is sized on `mde`, never on the difference seen so far: a small early difference would promise a wait that luck had set. The summary's "about N more days" is this one |
| `verdict` | `srm`, `winner`, `control` (the control is best), `beats_control`, `flat` (no difference worth having) or `running` (too early), with a one-sentence `summary` |
| `verdict.held`, `verdict.held_by` | No call, flat included, is made until the variants have 30 conversions each between them (a variant that converts poorly or not at all holds nothing the others settle) and the test has run a week (when the days are known). Until then the verdict is `running`, `held` names the call the numbers lean to, and `held_by` says what it waits for (`few_conversions`, `short_run`). The summary of a held call gives no chance: a leader's chance read every day reaches a high one on luck in many tests where the variants are the same. A window shorter than a week (`period=today`) is always held as `short_run` |
| `revenue_per_visitor` | Each variant's revenue per visitor compared the same way. A variant with fewer than two sales has no spread of its own, so it takes all variants' spread, and the comparison is held (`held: true`, no chances) until each has two |

`confidence` (95 unless set), `mde` and `control` (a variant's name, or a
destination's id; the first variant listed unless set) change what is
compared. The summary names no counts, so a user who may not see a
campaign's figures sees the sentence, the chances and the rates without the
visitors, conversions and revenue. For that user the figures a count could
be worked back from are left out too (z, the p-values, the chi-square, the
visitors and pace in the plan, the lift detectable now, the revenue's
standard error), and the rest are rounded: rates to two decimals of a
percent, chances and lifts to whole percents, losses to two significant
figures and days to one. The sentence then says the test waits for visitors
rather than for conversions. Until the variants have 30 conversions each
between them, a rate or a chance says a small test's counts too closely (two
conversions at 0.67% are 300 visitors), so that user sees no rate, lift,
chance, expected loss, days left or leader at all: the verdict is `running`
(or `srm`) with a sentence that says only that it is too early, and Setup ›
Landing Pages shows a dash in those columns. From the floor on, the rounded
figures appear.

The rates, the expected visitors, the split shares, the observed lift, the
z-test and the sample ratio check are the same, to 1e-9, as the split test checker's
(`tests/Stats/SplitTestAnalysisParityTest.php` runs both). The chances, the
ranges, the call and the plan are the app's own: the checker's flat prior
and fixed-sample test call differences that are not there when a test is
read every day.

## Which version earns the most

Beside the conversion rate, each version shows its **profit per visitor**:
what its clicks earned less what they cost, divided by its visitors, with
the version ahead named (`versions[].cost`, `versions[].profit_per_visitor`
and `profit` in the API). The cost is the one your reports show for the same
clicks: the share of an ad platform's bill where spend was imported, else
the click's own CPC.

A version's profit is **not known**, never 0, when:

- some of its visitors have no cost recorded (free traffic is not told apart
  from a cost nobody entered);
- its revenue is not in one currency, or not in the currency of the costs;
- the account's currency changed after the test's first visitor, or spend
  was imported in another currency while it ran.

With one version's profit not known no version is said to lead. Only the
conversion rate is tested for certainty: the profit is what the test has
seen so far.

## Send everyone to the winner

When the result is certain (the verdict is `winner` or `control` at 95%),
**Setup › Landing Pages** and **Setup › Redirector** show a button, **Send
everyone to** the winner, with the weights it changes. It sets the winner's
weight to 100 and the others' to 0, for the very next visitor. With an
[edge](../api/34-edge.md) connected, its visitors follow about 15 seconds later.
Nothing is removed. The message afterwards lists the weights as they were; set
them again to go back. That brings back the weights, not the results so far: the
count starts again at each change of the weights, so a test you resume starts
from its first visitor.

What the certainty covers: that the winner converts better than the first
version is the sequential test, and holds however often you look. With three
versions or more, that it is also the best of the others rests on the model's
chance (95% or more), which has no such guarantee. In simulated tests with two
challengers that both beat the first version and converted the same, one of
them was called the winner in 11% of tests (22 of 200). When two challengers
are close, let the test run on.

The button is not offered, and the page says why, when:

- another version earns more per visitor (by revenue, where profit is not
  known): which matters more is yours to say, and you can set the weights
  yourself;
- neither profit nor revenue per visitor can be compared, for example when
  the versions earned in different currencies;
- the winner's campaign or landing page was removed in Setup, or the rule is
  switched off;
- a redirector rule's split has no time recorded (it was last changed before
  1.9.82). Open **Advanced** and count from the day after its last change.
  Pick that day by when the rule changed, never by which day makes a result
  look better;
- the visitors since the day you named did not split as the rule's weights
  say now, so the weights changed after it. The page names the first day from
  which they did: count from that one.

For that last check the visitors of each day, and of every stretch of days, are
compared with the weights (days with few visitors are put together).
A split that never changed is refused in fewer than 1 in 1,000 readings
(about 2 in 10,000 in simulated tests). It looks only at how visitors split,
so it cannot see a destination's URL or a criterion edited before the upgrade
to 1.9.82, nor a change of weights too small or too short to show in the
visitors: count from after those yourself.

The result is worked out again when you press it. If it is no longer
certain, or the weights, the destinations or the rule were changed since the
page was opened, nothing is changed and the page says so. The API answers a
`409` whose `details.reason` says why:

| `details.reason` | Why nothing was changed |
| ---------------- | ----------------------- |
| `split_changed` | The split was edited after it was read |
| `other_winner` | Another version wins than the one named |

or the `reason_code` that the split test's `send_to_winner` has now:

| `reason_code` | Why no winner is offered |
| ------------- | ------------------------ |
| `filtered` | The test was read with a filter, a window or a setting of its own |
| `changed` | The split was edited while it was read |
| `switched_off` | The split is switched off |
| `already` | Every visitor goes to one version already |
| `not_comparable` | The numbers cannot be read yet (`problems` says why) |
| `not_certain` | The result is not certain |
| `split_time_unknown` | The rule has no time recorded and no `time_from` was sent |
| `split_not_steady` | Since `time_from` the visitors did not split as the weights say now |
| `destination_gone` | The winner's campaign or landing page was removed |
| `earnings` | Another version earns more per visitor, or earnings cannot be compared |

Editing the URL of a campaign or landing page that a rule sends to starts the
rule's count again, wherever you edit it: visitors before the edit went to
another address.

The same is `POST /landing-pages/{id}/split-test/winner` and
`POST /rotators/{id}/rules/{ruleId}/split-test/winner` (with `dry_run` and
`staged`), `p202 landing-page send-to-winner` and `p202 rotator
send-to-winner`, and the MCP tools `landing_page_send_to_winner` and
`rotator_send_to_winner`. A request carries the `state` of the split its
sender was shown, from `send_to_winner` in the split test's answer. Sent
twice, it changes nothing the second time and answers `changed: false`. A
proposal (`staged`) shows whoever approves it which version gets everyone and
each weight before and after (`preview`); one that would be refused now is not
recorded. What a refused proposal keeps (`last_error`) says nothing of what
the versions earned, since its proposer's role may not see that.

## Planning a test

**Analyze › Test Planner** says how big a test has to be before it starts:
the visitors each version needs to catch the smallest lift worth finding,
the days that takes, rounded up to whole weeks so every weekday counts the
same, and the day it can stop. Pick one of your landing page split tests or
rotator rules and its own clicks fill in the figures; or enter the rate a
new test starts from and its traffic. The same answer is `GET
/reports/test-plan` (figures given), `GET /landing-pages/{id}/test-plan`,
`GET /rotators/{id}/rules/{ruleId}/test-plan` and `GET
/maxx/experiments/{key}/test-plan`; `p202 report test-plan`,
`p202 landing-page test-plan`, `p202 rotator test-plan` and
`p202 maxx experiment test-plan`; and the MCP tools `report_test_plan`,
`landing_page_test_plan`, `rotator_test_plan` and `maxx_experiment_test_plan`.

From a test's own clicks, over the report window and filters (real clicks
unless `show` says otherwise):

- the rate is that of all its versions' clicks together, and the traffic its
  clicks of the last 7 days of the window (the average since its first click
  when it has run less than a week);
- a rule's clicks count from when its split was last set, as for its results;
- the versions and weights are its own: a version with weight 0 is not
  tested, and the version with the smallest share sets the pace;
- it started on its first click, and its progress is the version furthest
  behind.

Any of these can be given instead (`baseline`, `visitors_per_day`, `start`).

What it says:

| Field | What it means |
|---|---|
| `visitors_needed_per_variant` | What each version needs to catch a lift of `mde` (10% of the rate unless set) at the chosen confidence (95%) and power (80%) with the results' own test (`settings.rule` `sequential`): the count at which, with that chance, the lift crosses the boundary the results call on, two-sided, each challenger held to the confidence divided by the number of challengers (Bonferroni), and never fewer than 30 conversions a version. It is 1.7 to 2.4 times what a test read once at a fixed count needs, the price of a test that can be read every day |
| `weeks`, `planned_end` | The days that takes, in whole weeks, and the day it can stop. `status` is `ok` up to 4 weeks, `warn` up to 8 and `bad` beyond |
| `curve` | The smallest lift it can catch if it stops after each day |
| `faster` | What it can catch in 2 or 4 weeks, the traffic that finishes it in 4, and how long it takes with only two versions, from a rate further up the funnel (`upstream`), or at 90% confidence |
| `power_check` | Given an `end`: its chance of catching the lift by then, the smallest lift it can catch by then, and whether that is enough |
| `progress` | For a test that has run: the visitors the version furthest behind has, its chance of catching the lift now, and how many days all versions need at their scheduled traffic shares |

A test that would need more than 10 years (520 weeks) at its traffic is not
planned: the answer says so, and that a larger lift or more traffic is the
way to a plan. A test's own plan is its traffic in another form, so it needs a
role with access to campaign data, as Analyze › Test Planner does; any role can
plan from figures it sends (`GET /reports/test-plan`).

The plan and the results use one rule, so a test run the weeks it says is
called with the chance it says (`tests/Stats/TestSizingTest.php` holds the
counts to the results' own). The results can be read every day: they call a
winner only once it holds however often they are read, so a lift larger
than the one planned for can be called sooner. `one_sided` and
`correction=none` are refused for these plans, since the results test both
directions and split the confidence.

A Maxx experiment is called by Maxx's own engine, so its plan is a
fixed-sample one (`settings.rule` `fixed`): a two-proportion z-test, with
`one_sided` and `correction=none` available, the same, to 1e-9, as the test
duration planner's (`tests/Stats/TestSizingParityTest.php` runs both). Maxx
shifts its traffic toward the version that is winning, so its plan, which
assumes the split stays as it is, is a guide.

## Which price wins

When the versions of a test sell at different prices, the question is not
which one converts best but which one earns the most per visitor: a dearer
price that loses a few buyers can still win. The same test, a landing page's
variants or a rotator rule's destinations, is read as a price test at
`GET /landing-pages/{id}/price-test` and
`GET /rotators/{id}/rules/{ruleId}/price-test` (`reports:read`),
`p202 landing-page price-test <id>` and
`p202 rotator price-test <rotator_id> <rule_id>`, and the MCP tools
`landing_page_price_test` and `rotator_price_test`. Once every variant has
sold and the variants sell at different prices (`prices_differ`: stated
prices a cent or more apart, average sales further apart than 1.96 times
their combined standard error), **Setup › Landing Pages** shows **Observed
average sale prices** under **Split test** when the amounts can be
verified. Request a profitability comparison through the API, CLI, or MCP
tool with the fixed prices for the tested versions.

What it counts, for each version the test sends visitors to:

- Visitors are counted as for the split test.
- A buyer is a click with a counted sale (a refunded one included), and
  revenue what those clicks earned, net of refunds.
- Refunds are the buyers with a counted refund in the conversion ledger, and
  what each refund gave back is the ledger's own amount, so a partial refund
  costs what it cost. When no positive-weight version has a refund, the
  model uses a refund share of 0 and `refunds_tracked` is false. Disabled
  versions still show their own refund history. Otherwise each price's
  refund share starts from every price's share together, weighed as 10
  buyers, so a price whose few buyers have not yet asked for a refund is not
  read as one nobody refunds.
- A version's price is what its buyers paid on average before refunds
  (`price_from: average_sale`), unless `prices` states one per tested
  version, comma-separated in the test's order (`price_from: stated`). An
  average of a few sales is itself uncertain, so `prices_differ` weighs an
  average sale with its standard error.
- `cost_per_sale` (0 unless set) comes off every sale.

Prices and costs you enter are in the account currency. Visitors, buyers, and
refund counts stay visible to roles with campaign data when historical amounts
cannot be verified in that currency. Affected versions omit observed monetary
fields, and the overall comparison explains why it was withheld. A segment can
be compared when its figures and the overall refund amounts it uses are verified.

What it says, in `analysis`:

| Field | What it means |
|---|---|
| `prices[].chance_best` | The chance this price really earns the most per visitor, from 40,000 draws of each price's buyer rate, refund share and, for an average sale, price (drawn the same way each time) |
| `prices[].revenue_per_visitor` | What a visitor is worth at this price once refunds and the cost per sale come off, with its 90% range (`_low`, `_high`) |
| `prices[].expected_loss` | The revenue per visitor you would give up, on average, by keeping this price if it is not really the best; `loss_per_month` the same at the last 7 days' traffic |
| `verdict.kind` | `clear` (the pick is best with the confidence asked, 95% unless `confidence` says otherwise, and the sequential test agrees), `safe` (not certain, but what keeping it risks is under 1% of what it earns per visitor) or `open`, with a one-sentence `summary` |
| `verdict.sequential_p` | The split test's sequential test of the pick's revenue per visitor against every other price's (on its log, Bonferroni over the other prices): a clear call needs it within 1 - confidence, so a test read every day calls a difference that is not there no more often than that |
| `verdict.held`, `verdict.held_by` | A call waits until the test has run a week (`short_run`) and its prices have 30 buyers each between them (`few_buyers`): until then the verdict is `open`, `held` is the call the numbers lean to, and the summary names the price ahead with no chance |
| `plan` | How many visitors each price needs for the sequential test to find a difference of `mde` in revenue per visitor (10% unless `mde` says otherwise, as a percent) at 80% power, and how many more visitors and days at the recent traffic that takes; sized on every price's buyers together, never on the difference seen so far. `out_of_reach` past a trillion visitors or ten years |
| `few_sales`, `warnings` | The prices with fewer than 10 sales; `few_sales` when there are any, and `uneven_traffic` when one price had more than 1.5 times the visitors of another; `split_time_unknown` for a rule with no `split_set_at` read without `time_from`, whose summary says the call is not certain |

A version with no sale yet has no price, so the answer is its `problems`
until it sells or `prices` states one. With `segment` (`country`, `region`,
`device_type`, `platform`, `browser`, `ppc_network` or `ppc_account`) the
answer adds `segments`: the same verdict for each of the biggest groups of
the test's clicks (10 unless `segment_limit` says up to 25), at each
version's overall price, with `differs` where a settled pick is not the
test's. Reading many groups finds a winner in one by chance, so a group's
clear call stands only when its `sequential_p` passes Holm's step-down
across every group read; otherwise it is held (`held_by: many_segments`) and the summary says
to go by the whole test.

A role without access to campaign data reads a price test as it reads a
split test: no visitors, buyers, revenue or refunds, and nothing those
counts can be worked back from. Until the prices have 30 buyers each
between them, the verdict is `open` with no `pick`, and a rate, a chance or
a revenue per visitor shows as null (on Setup › Landing Pages, as a dash).
From there the rates show to 4 places, chances and shares to 2, revenue per
visitor and expected loss to 2 significant figures, prices and what a
refund gave back to the cent, the visitors still needed and the money a
month are left out, and the days still needed show to 1 significant
figure.

Where no refund is counted, the chances, ranges and call are the same, to
1e-9, as the price test checker's
(`tests/Stats/PriceTestAnalysisParityTest.php` runs both). The hold, the
sequential test, the refund share's starting point, the drawn average sale
and the plan are the app's own: the checker's flat refund prior reads a
price with few buyers as never refunded, and its call is made the first
time the chance crosses the line, however early and however often it was
read before.

## Maxx tests

A Maxx experiment is read the same way, one section at a time:
`GET /maxx/experiments/{key}/results`, `p202 maxx experiment results <key>`,
and the MCP tool `maxx_experiment_results`. Maxx moves visitors toward the
variants that are winning, so there is no sample ratio check and no z-test,
and the days left are the slowest contender's. The comparison needs Maxx
to confirm that measurements are settled and from the current setup
([Maxx API](../api/31-maxx.md#results)).

## What it does not do

- With parallel tracking, the C4 the ad platform's tracking template sends
  is written over the click's after the page's pageview, as every C4 from
  the template is.
- When the test cannot be read (a database failure), the page runs as if it
  had none for that view, and the failure is in the server's error log; the
  visitor's kept variant is not forgotten.
- Sales that have not arrived yet are not waited for: a click from the last
  few days whose conversion comes later counts as not converted for now.
  Read a test over a window that ends a few days ago when sales come late.
- For a rotator rule last changed before 1.9.82, the sample ratio check
  compares the window's traffic with the weights the rule has now. Read such
  a rule over a window that starts after its last change.
