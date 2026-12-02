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

## Steps

1. **Weeks.** The last full week against the week before, and against the average of the 4 weeks before that.
2. **Headline numbers.** Spend, conversions, cost per conversion or return on ad spend, and conversion rate. Mark each change as real or noise by the test below.
3. **Why.** Split the change in cost per conversion into its parts (formula below). Name the biggest part, and any part that pulled the other way.
4. **What moved it.** The two campaigns or traffic sources whose conversions or spend changed most, in amounts as well as percentages.
5. **Odd days.** For each day, robust z = (value − median of the last 28 days) ÷ (1.4826 × median absolute deviation). Flag |z| ≥ 3, once the usual weekday pattern is allowed for.
6. **Sales still to come.** When the last days look weak, check whether they are only incomplete before calling it a drop.
7. **Pacing.** Spend so far this month, and the month end it is heading for: spend so far ÷ days so far × days in the month, against the budget.
8. **Three actions,** the most money first.

## The maths

- Cost per conversion = cost per 1,000 impressions ÷ (1,000 × click-through rate × conversion rate). In logs: ln(CPA now ÷ CPA before) = ln(CPM ratio) − ln(CTR ratio) − ln(CVR ratio), and each term is that part's share of the change. For return on ad spend, add ln(average order value ratio) and turn the signs round.
- Conversions moved because spend moved and cost per conversion moved: ln(conversion ratio) = ln(spend ratio) − ln(CPA ratio).
- A change is real when |ln(ratio)| ÷ √(1/a + 1/b) ≥ 1.96, with a and b the conversions behind each side (clicks, for click-through rate and click prices). Under 3% counts as steady whatever the test says.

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

Pacing: {spend so far} of {budget}, heading for {month end}.
```

Keep it under 150 words above the table. If nothing real changed, say so plainly rather than tell a story.
