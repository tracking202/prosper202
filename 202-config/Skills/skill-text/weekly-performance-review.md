# Weekly performance review

A short, honest review of the week: what happened, why it happened, and the three things to do this week.

{{account_defaults}}

{{guardrails}}

## Get the data

**Exports pasted into the chat.** Campaign by day for the last 5 weeks, with spend, impressions, clicks, conversions and value, and the monthly budget if pacing matters.

{{export_rules}}

**Prosper202.**

{{prosper202_calls}}

{{prosper202_note}}

## Report availability

Use `get_more_tools` with the task "sales still to come" or "monthly budget pacing" if the corresponding deferred MCP tool is not listed. When available, check the installed server's `/capabilities`: `features.report_late_sales` and `features.report_pacing` independently confirm API support. A tool being documented, or a release version being 1.9.81, is not proof it is installed. Do not assume `report_pacing` is available merely because it is described here.

A report 404 when its capability is absent means fall back; 403 means access is denied, so disclose the restriction and use only otherwise permitted data; 422 means correct the invalid parameter instead of silently falling back. If a capability is advertised but the tool is not discoverable, disclose the connector limitation and use the fallback rather than inventing a result. Both reports accept normal report filters but refuse `period`, `time_from` and `time_to`; use their own documented windows. Keep the observed and projected scopes, conversion definitions and account timezone consistent.

If the source is a pasted ad-platform export, use observed figures only. Do not fabricate Prosper202 delay projections or probabilistic pacing intervals from exports.

## Steps

1. **Weeks.** The last full week against the week before, and against the average of the 4 weeks before that. Prosper202 counts a sale on its click's day, so the most recent weeks are still collecting sales: compare like with like (step 6 and "Comparing weeks" below), never a young week's sales so far with an older week's final count.
2. **Headline numbers.** Spend, conversions, cost per conversion or return on ad spend, and conversion rate. Mark each change as real or noise by the test below.
3. **Why.** Split the change in cost per conversion into its parts (formula below). Name the biggest part, and any part that pulled the other way.
4. **What moved it.** The two campaigns or traffic sources whose conversions or spend changed most, in amounts as well as percentages.
5. **Odd days.** For each day, robust z = (value − median of the last 28 days) ÷ (1.4826 × median absolute deviation). When the median absolute deviation is 0 (most days the same, as with few conversions), use 1.2533 × the mean absolute deviation instead; when that is 0 too, the days do not vary enough to call one odd, so say so rather than divide by 0. Flag |z| ≥ 3, once the usual weekday pattern is allowed for. Judge conversions only on days whose sales are in (`sales_expected` where step 6 gives it, otherwise leave out the days still collecting sales): a recent day short of its late sales is not an odd day.
6. **Sales still to come.** For delayed conversions, prefer `report_late_sales` with `days: 49`, `horizon: 30`, `history: 90` and the observed reports' filters (including `show: real`). Increase the horizon, up to 120 days, when the expected conversion cycle is longer. The answer's window includes today, and 49 days reach back over the review week, the week before and the 4 weeks before that whatever the weekday: select each week's dates from `data.days`, never treat `data.totals` as last week's total. Only when every needed day's `estimate_known` is true, add daily `sales_seen`, `sales_to_come` and `sales_expected` to obtain separate observed and projected **point estimates** for the week. Never add daily `sales_low` or `sales_high` quantiles into a made-up weekly interval: the API only supplies valid 10th–90th percentile intervals for individual days and its whole rolling window. Show daily intervals when useful, or say that a weekly uncertainty interval is unavailable. Inspect `curve.basis`, `sales_after_horizon` and null values. Where the model is unavailable, use `attribution_breakdown` to diagnose click-versus-conversion timing, **not** to quantify future sales. With `late_days: 0`, rely on observed sales unless recording delays are evident.
7. **Monthly pacing.** When the deferred `report_pacing` tool and `features.report_pacing` are available, use its current-month forecast at the monthly budget's scope. Supply `budget` only when known, `target_cpa` only for a valid monetary cost-per-sale target (never a ROAS multiplier), and `daily_budget` plus `platform` only when those current settings are known. Check `tracked`; report observed spend through yesterday, `forecast.spend.mid` and its 10th–90th percentile `low`/`high` range, `chance_over_budget` only with a supplied budget, and applicable `plan.daily_budget`, `plan.set_by`, `plan.flags` and `target.state`. The plan is a recommendation, not a change made on the ad platform. The forecast does not incorporate `report_late_sales` results. Without Pacing, use observed spend through yesterday divided by completed calendar days times total days in the month; label this as a rough straight-line extrapolation with **no** probability or interval. If no day is complete or spend is unavailable, say that pacing cannot be calculated. If budget is known, remaining budget divided by days left (including today) is a simple required daily average, not a platform-aware daily-budget recommendation.
8. **Three actions,** the most money first.

## The maths

- Cost per conversion = cost per 1,000 impressions ÷ (1,000 × click-through rate × conversion rate). In logs: ln(CPA now ÷ CPA before) = ln(CPM ratio) − ln(CTR ratio) − ln(CVR ratio), and each term is that part's share of the change. For return on ad spend, add ln(average order value ratio) and turn the signs round.
- Conversions moved because spend moved and cost per conversion moved: ln(conversion ratio) = ln(spend ratio) − ln(CPA ratio).
- A change is real when |ln(ratio)| ÷ √(1/a + 1/b) ≥ 1.96, with a and b the conversions behind each side (clicks, for click-through rate and click prices). Under 3% counts as steady whatever the test says.

## Comparing weeks

- **Like with like.** Every conversion figure in the weeks table (and in cost per conversion, conversion rate and return) is the week's expected final count, the sum of its days' `sales_expected`, when step 6 gives every day of every compared week with `estimate_known: true`. A week whose days all have `sales_to_come` of 0 (or under 1% of `sales_expected`) is complete, and its observed count is its final count. Income is treated the same way where the late-sales answer gives it.
- **Uncertainty of a projected week.** A projected count is less certain than a counted one, so widen the test for it: with s = the sum of the week's daily (`sales_high` − `sales_low`) ÷ 2.563, use 1/a + (s ÷ a)² in place of 1/a. Adding the daily spreads assumes the days' errors move together, which over-states the week's uncertainty: the test is conservative, and s is never shown as a weekly range.
- **When it cannot be projected.** If any compared day lacks a known estimate, compare only weeks that are complete, and give the young week's sales so far as provisional, with how many of its days are still collecting sales; call no drop in its conversions, cost per conversion or return real.

## Observed versus projected

- **Observed comparisons:** `report_summary`, `report_timeseries` and `report_breakdown` supply the recorded spend, clicks and sales so far. Where a week is still collecting sales, its conversions in the table are its expected final count ("Comparing weeks"), labelled as projected, never silently.
- **Late-sales arithmetic:** `sales_expected` already includes `sales_seen`; `sales_to_come` is only the additional expected sales. For a completed week, sum same-scope per-day point estimates only if every day is present and `estimate_known: true`. Do not average daily CPA or ROI: recompute any expected weekly CPA from summed cost and projected sales, and expected ROI from summed projected income and spend, only when the denominators and projections are known.
- **Uncertainty:** `sales_low` and `sales_high` are 10th–90th percentile bounds for their own row, not additive weekly bounds. A rolling-window `data.totals` is not an arbitrary full week's total. Never present a fabricated weekly credible interval.
- **Unknown and masked results:** With `estimate_known: false`, null projections, missing days, or `masked: true`, report what is permitted and observed, state that a full-week projection is unavailable, and do not substitute zeros.
- **Evidence quality:** Identify `curve.basis` (`measured`, `blended`, `account` or `preset`). A preset is an assumption. If `sales_after_horizon` is material, disclose that sales arriving after the model horizon are excluded; consider a longer horizon.
- **Comparable scopes:** Match date boundaries, currency, filters, traffic-source grouping and the definition of a conversion. A `ppc_network` delay estimate cannot automatically be allocated to specific campaigns or `ppc_account` rows. Compare a projected week with complete or projected weeks only, and label the change as on projected sales.
- **Statistics:** Apply the change test to comparable counts, widened for a projected week as "Comparing weeks" says. A 10th–90th percentile projection interval is not itself evidence of a week-over-week change.
- **Model independence:** `report_pacing` forecasts this month's spending from historical days; its conversions forecast is not Late Sales adjusted. Never add projected late conversions to `forecast.conversions` or merge the models into a single prediction.
- **Actions:** Avoid cutting recent sources solely for weak observed CPA or ROI while conversions are incomplete. Distinguish confirmed losses from provisional risks.

## Output

```markdown
**Week of {dates}: {a one-sentence headline}.**

{What happened, in 2 sentences with numbers.} {Why, in 1 or 2 sentences naming the biggest driver.} {Anything to watch: an odd day, tracking, sales still to come.}

| | Last week | Week before | 4-week average |
|---|---|---|---|
| Spend | | | |
| Conversions | | | |
| Cost per conversion or return | | | |
| Conversion rate | | | |

**This week**
1. {Action}: {why, with the number}.
2. ...
3. ...

**Recent sales completeness ({completed review-week dates}; as of {model timestamp})**
Observed: {sales_seen for matched dates, if permitted}.
Projected final: {sum of sales_expected point estimates, if all days known}.
Additional expected: {sum of sales_to_come, if known}.
Expected CPA/ROI: {recomputed same-week figures, if known}.
Daily 10th–90th percentile intervals: {relevant dates, or omitted}; a combined full-week interval is not available from daily bounds.
Evidence: {curve.basis and any horizon, masking or missing-estimate warning}.
Fallback: {observed-only results and attribution timing, never an invented forecast}.

**Monthly pacing**
Observed through {yesterday in account timezone}: {spend} of {budget, if supplied}.
Model-based month end: {median}, 10th–90th percentile {low}–{high} (only if supported and tracked).
Chance over budget: {percentage, only if returned with budget}.
Suggested daily budget: {amount, set_by and flags, only if returned}.
Otherwise: rough straight-line month-end extrapolation {amount, if computable}; no confidence range or exceedance probability.
```

Keep it under 150 words above the table. If nothing real changed, say so plainly rather than tell a story.
