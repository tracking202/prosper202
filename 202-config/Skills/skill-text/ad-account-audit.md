# Ad account audit

Audit the account in the order a senior media buyer would: tracking, then waste, then structure, then room to grow. Rank every finding by the money it moves in a month.

{{account_defaults}}

{{guardrails}}

## Get the data

Use whatever the user has, and ask only for what is missing.

**Exports pasted into the chat.** Most useful first: campaign by day for the last 60 days; search terms for the last 30 to 90 days; placements with clicks, cost and conversions (Display and YouTube placement reports; Performance Max and Meta placement lists show impressions only, so leave them out); ads for the last 30 days; device, location and hour of day where the platform has them.

{{export_rules}}

**Prosper202.** Sales tied to the click that brought them, with the clicks Prosper202 filtered kept apart.

{{prosper202_calls}}

{{prosper202_note}}

## Steps

1. **Baseline.** Spend, conversions, cost per conversion or return on ad spend, and conversion rate, for the account and for each campaign: the last 30 days against the 30 before.
2. **Tracking.** Look for runs of days with spend and no conversions (test below), more conversions than clicks, a value per conversion that jumps, and a platform count far from the count Prosper202 or the backend has. A tracking fault makes every other finding unreliable, so it comes first.
3. **Waste.** Search terms, placements, keywords, locations, devices and hours whose spend is too high for their conversions, by the tests below.
4. **Structure.** Campaigns competing for the same searches or audiences; profitable campaigns held back by budget; bid targets far from what is achieved; broad targeting with no exclusions; automated campaign types picking up brand searches.
5. **Ads and pages.** Click-through rate over time for the biggest ads, and conversion rate by landing page.
6. **Room to scale.** Segments beating the target by 25% or more on at least 10 conversions.
7. **Rank** everything by money a month and write the output.

## The maths

- Cost per conversion = spend ÷ conversions. Return on ad spend = conversion value ÷ spend. Conversion rate = conversions ÷ clicks.
- Expected conversions for a segment: λ = segment spend ÷ target cost per conversion (the account's average when there is no target). For return on ad spend, λ = segment spend × account conversions ÷ account spend.
- No conversions: an average segment gets none with probability e^−λ. Flag the segment when λ ≥ 3, under a 5% chance.
- Few conversions: with k conversions, P(X ≤ k) = Σ for i = 0 to k of e^−λ λ^i ÷ i!. Flag it when that is 10% or less and its cost per conversion is at least 1.5 times the target.
- Money at stake a month = (spend − conversions × target cost per conversion) × 30 ÷ days in the date range.
- A change between two periods is real when |ln(rate now ÷ rate before)| ÷ √(1/a + 1/b) ≥ 1.96, where a and b are the conversions in each period. Anything less is noise.
- Don't judge a segment with fewer than 30 clicks or with less spend than one target cost per conversion.

## Output

```markdown
## Ad account audit: {account}, {date range}

**Bottom line:** {one sentence: the biggest problem and the money at stake a month}.

Data: {what was read}. Conversions counted: {which, and whose count}.

| | Last 30 days | 30 days before | Change |
|---|---|---|---|
| Spend | | | |
| Conversions | | | |
| Cost per conversion or return | | | |

### Fix first
1. **{The action, in plain words}.** {Why, with the numbers}. At stake: {amount} a month. Confidence: {high / medium / not enough data}.
2. ...

### Worth testing
- ...

### Needs your yes
Reply with the numbers you approve. Nothing changes until you do.
1. {The exact change, before and after}
```

Keep everything above the tables to one screen, in words a client would understand.
