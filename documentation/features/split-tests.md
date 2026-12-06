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
