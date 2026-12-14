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

When the page has a test, **Setup › Landing Pages** shows its results under
**Split test** as you edit the page: one sentence that says what the numbers
mean so far, and a row for each variant with its weight, visitors,
conversions, conversion rate, its chance of really converting best, and its
expected loss. The same answer is `GET /landing-pages/{id}/split-test`,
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
- A conversion is a click with a lead. With `metric=click_throughs` a landing
  page's test counts the clicks that went on to the offer instead.
- Filtered clicks (bots, repeat visits, the click filter) are left out unless
  `show` says otherwise, as in the reports. The window, the filters and
  `show` are the reports' own.
- Revenue per visitor is compared when a variant earned and the ledger
  verifies a common currency. For mixed or unverified units, the report
  withholds revenue and still compares conversion rates.

What it says:

| Field | What it means |
|---|---|
| `chance_best` | The chance this variant really converts best, from 40,000 draws of each variant's rate (a beta distribution on its visitors and conversions, drawn the same way each time, so the same numbers give the same answer) |
| `expected_loss` | How much conversion rate, on average, you would give up by picking this variant if it is not really the best, as a share of the control's rate (of all variants' rate while the control has none; none until a variant has converted) |
| `lift`, `lift_low`, `lift_high` | The difference from the control, and the range it is likely in at the chosen confidence |
| `p_value_holm` | The z-test of each variant against the control, corrected for comparing several at once (Holm) |
| `sample_ratio` | Whether visitors split as the weights say (a chi-square test). A `mismatch` (p below 0.001, over 200 visitors) means something drops or misroutes visitors, so no winner is called until it is fixed |
| `plan.more_days` | The split test checker's plan: about how many more days, at the last 7 days' traffic (the average since the test's first click when it has run less than a week), the test needs to confirm the difference it shows now at 80% power, as if every variant had the same visitors; `more_days_for_mde` the days to find the smallest difference worth finding (`mde`, 10% unless set) |
| `plan.more_days_to_call` | The days until a call can be made: until the difference it rests on is confirmed at 90% power with the visitors each variant really gets at the test's weights (a variant at weight 10 waits for its own visitors, not the average's). The summary's "about N more days" is this one. None when the variants convert the same, since no wait would end |
| `verdict` | `srm`, `winner`, `control` (the control is best), `beats_control`, `flat` (no difference worth having) or `running` (too early), with a one-sentence `summary` |
| `verdict.held`, `verdict.held_by` | A winner, a best control or a challenger beating the control is not called until the variants have 30 conversions each between them (a variant that converts poorly or not at all holds nothing the others settle), the test has run a week (when the days are known), and it has the visitors `more_days_to_call` waits for. Until then the verdict is `running`, `held` names the call the numbers lean to, and `held_by` says what it waits for (`few_conversions`, `short_run`, `sample_size`). The results are read again on every look, and a call made on the first look that crosses the line is a call made on luck: with variants that convert the same, looked at daily, the call without the hold named a winner or a best control in about a third of tests; with the hold, under 5% in every setup measured (2, 3 and 5 variants, equal and uneven weights, 3% to 10% conversion, 30 and 90 days). `flat` (no difference worth having) is not held. A window shorter than a week (`period=today`) is always held as `short_run` |

`confidence` (95 unless set), `mde` and `control` (a variant's name, or a
destination's id; the first variant listed unless set) change what is
compared. The summary names no counts, so a user who may not see a
campaign's figures sees the sentence, the chances and the rates without the
visitors, conversions and revenue. For that user the figures a count could
be worked back from are left out too (z, the p-values, the chi-square, the
lift detectable now, the revenue's standard error), and the rest are
rounded: rates to two decimals of a percent, chances and lifts to whole
percents, losses to two significant figures and days to one. The sentence
then says the test waits for visitors rather than for conversions. Until the
variants have 30 conversions each between them, a rate or a chance says a
small test's counts too closely (two conversions at 0.67% are 300 visitors),
so that user sees no rate, lift, chance, expected loss, days left or leader
at all: the verdict is `running` (or `srm`) with a sentence that says only
that it is too early, and Setup › Landing Pages shows a dash in those
columns. From the floor on, the rounded figures appear.

The numbers are the same, to 1e-9, as the split test checker's
(`tests/Stats/SplitTestAnalysisParityTest.php` runs both), and so is the call
before it is held. What the app adds (`more_visitors_to_call`,
`more_days_to_call`, the hold) is its own.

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
- the versions and weights are its own: a version with weight 0 is not
  tested, and the version with the smallest share sets the pace;
- it started on its first click, and its progress is the version furthest
  behind.

Any of these can be given instead (`baseline`, `visitors_per_day`, `start`).

What it says:

| Field | What it means |
|---|---|
| `visitors_needed_per_variant` | What each version needs to catch a lift of `mde` (10% of the rate unless set) at the chosen confidence (95%) and power (80%): a two-proportion z-test, each challenger held to the confidence divided by the number of challengers (Bonferroni; `correction=none` turns it off), `one_sided` to look only for a lift |
| `weeks`, `planned_end` | The days that takes, in whole weeks, and the day it can stop. `status` is `ok` up to 4 weeks, `warn` up to 8 and `bad` beyond |
| `curve` | The smallest lift it can catch if it stops after each day |
| `faster` | What it can catch in 2 or 4 weeks, the traffic that finishes it in 4, and how long it takes with only two versions, from a rate further up the funnel (`upstream`), or looking only for a lift |
| `power_check` | Given an `end`: its chance of catching the lift by then, the smallest lift it can catch by then, and whether that is enough |
| `progress` | For a test that has run: the visitors the version furthest behind has, its chance of catching the lift now, and how many days all versions need at their scheduled traffic shares |

A test that would need more than 10 years (520 weeks) at its traffic is not
planned: the answer says so, and that a larger lift or more traffic is the
way to a plan. A test's own plan is its traffic in another form, so it needs a
role with access to campaign data, as Analyze › Test Planner does; any role can
plan from figures it sends (`GET /reports/test-plan`).

Stopping early, on the first day a version looks ahead, gives false winners:
run it the weeks it says. A Maxx experiment shifts its traffic toward the
version that is winning, so its plan, which assumes the split stays as it is,
is a guide. The numbers are the same, to 1e-9, as the test duration
planner's (`tests/Stats/TestSizingParityTest.php` runs both).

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
sold and the variants sell at different prices, **Setup › Landing Pages**
shows **Observed average sale prices** under **Split test** when the amounts
can be verified. Request a profitability comparison through the API, CLI,
or MCP tool with the fixed prices for the tested versions.

What it counts, for each version the test sends visitors to:

- Visitors are counted as for the split test.
- A buyer is a click with a counted sale (a refunded one included), and
  revenue what those clicks earned, net of refunds.
- Refunds are the buyers with a counted refund in the conversion ledger, and
  what each refund gave back is the ledger's own amount, so a partial refund
  costs what it cost. When no positive-weight version has a refund, the
  model uses a refund share of 0 and `refunds_tracked` is false. Disabled
  versions still show their own refund history.
- A version's price is what its buyers paid on average before refunds
  (`price_from: average_sale`), unless `prices` states one per tested
  version, comma-separated in the test's order (`price_from: stated`).
- `cost_per_sale` (0 unless set) comes off every sale.

Prices and costs you enter are in the account currency. Visitors, buyers, and
refund counts stay visible to roles with campaign data when historical amounts
cannot be verified in that currency. Affected versions omit observed monetary
fields, and the overall comparison explains why it was withheld. A segment can
be compared when its figures and the overall refund amounts it uses are verified.

What it says, in `analysis`:

| Field | What it means |
|---|---|
| `prices[].chance_best` | The chance this price really earns the most per visitor, from 40,000 draws of each price's buyer rate and refund share (beta distributions, drawn the same way each time) |
| `prices[].revenue_per_visitor` | What a visitor is worth at this price once refunds and the cost per sale come off, with its 90% range (`_low`, `_high`) |
| `prices[].expected_loss` | The revenue per visitor you would give up, on average, by keeping this price if it is not really the best; `loss_per_month` the same at the last 7 days' traffic |
| `verdict.kind` | `clear` (the pick is best with the confidence asked, 95% unless `confidence` says otherwise), `safe` (not certain, but what keeping it risks is under 1% of what it earns per visitor) or `open`, with a one-sentence `summary` |
| `more` | For an open test, about how many times the visitors so far (`factor`), how many more visitors, and at the recent traffic how many more days should settle it if the rates hold; `factor: null` when even 32 times may not |
| `few_sales`, `warnings` | The prices with fewer than 10 sales; `few_sales` when there are any, and `uneven_traffic` when one price had more than 1.5 times the visitors of another |

A version with no sale yet has no price, so the answer is its `problems`
until it sells or `prices` states one. With `segment` (`country`, `region`,
`device_type`, `platform`, `browser`, `ppc_network` or `ppc_account`) the
answer adds `segments`: the same verdict for each of the biggest groups of
the test's clicks (10 unless `segment_limit` says up to 25), at each
version's overall price, with `differs` where a settled pick is not the
test's.

A role without access to campaign data reads a price test as it reads a
split test: no visitors, buyers, revenue or refunds, and nothing those
counts can be worked back from. Until the prices have 30 buyers each
between them, the verdict is `open` with no `pick`, and a rate, a chance or
a revenue per visitor shows as null (on Setup › Landing Pages, as a dash).
From there the rates show to 4 places, chances and shares to 2, revenue per
visitor and expected loss to 2 significant figures, prices and what a
refund gave back to the cent, and the traffic still needed and the money a
month are left out.

The numbers are the same, to 1e-9, as the price test checker's
(`tests/Stats/PriceTestAnalysisParityTest.php` runs both).

## Maxx tests

A Maxx experiment is read the same way, one section at a time:
`GET /maxx/experiments/{key}/results`, `p202 maxx experiment results <key>`,
and the MCP tool `maxx_experiment_results`. Maxx moves visitors toward the
variants that are winning, so there is no sample ratio check and no z-test,
and the days left are the slowest contender's. When Maxx labels which
measurements have finished collecting, the comparison uses the settled
measurements from the current setup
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
- The sample ratio check compares the window's traffic with the weights the
  test has now. After a weight change, read the test over a window that
  starts at the change, or the old traffic reads as a mismatch.
- With three variants or more, the call reads the chances; the Holm-corrected
  p-values are reported beside it and do not decide it.
