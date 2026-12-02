# Creative fatigue check

Find the ads that are wearing out before their cost per conversion shows it, and say what to make next.

{{account_defaults}}

{{guardrails}}
- Never pause the last active ad in an ad set or ad group, and never pause an ad on fewer than 7 days of data.

## Get the data

**Exports pasted into the chat.** Ads by day for the last 30 to 60 days: Day, Campaign, Ad set or ad group, Ad name, Impressions, Reach and Frequency where available, Clicks (link clicks on Meta), Spend, Conversions and Value. Ad names that describe the creative (hook, format, offer) make the brief much better.

{{export_rules}}

**Prosper202.** Sales by creative, when the tracking link passes the ad (as the text ad, `utm_content`, or one of `c1` to `c4`).

{{prosper202_calls}}
- Impressions, click-through rate and frequency come from the ad platform's export.

{{prosper202_note}}

## Steps

1. **Which ads to judge.** At least 7 days live and 3,000 impressions; list the rest as too new to judge.
2. **Each ad's best week.** The 7 days with its highest click-through rate after its first 2 days, once delivery has settled.
3. **Decline.** The last 7 days against the best week: click-through rate, conversion rate, cost per conversion.
4. **Real or noise.** Test the change in click-through rate with the formula below.
5. **Trend.** Fit ln(daily click-through rate) against the day number, weighting each day by its impressions. The slope is the daily rate of decline, and the days until the ad falls to half its best click-through rate = ln(0.5 ÷ its share of the best now) ÷ slope.
6. **Frequency.** Where frequency is available, check whether click-through rate falls as frequency rises (the same fit against frequency). Rising frequency with a falling click-through rate is fatigue; a falling click-through rate at steady frequency points more to the audience or the auction.
7. **Label** each ad: Fresh, Watch (down 15 to 30%, or a real downward slope), Tired (down 30% or more, and real), or Broken (spend with no clicks or conversions).
8. **Brief.** Set the best quarter of ads by cost per conversion against the worst quarter, on whatever the names or the user tell you: hook, format, length, offer, angle. Write a short brief for 3 new ads.

## The maths

- Click-through rate = clicks ÷ impressions. A change between two windows is real when |ln(CTR now ÷ CTR best)| ÷ √(1/clicks now + 1/clicks best) ≥ 1.96.
- Weighted fit: slope = Σ w (x − x̄)(y − ȳ) ÷ Σ w (x − x̄)², with y = ln(CTR), x = the day, w = impressions, and x̄ and ȳ the weighted means.
- Spend at risk = the ad's spend in the last 7 days × (1 − CTR now ÷ best CTR).

## Output

```markdown
## Creative fatigue: {date range}

{One sentence: how many ads are tired, and how much spend they carry.}

| Ad | Status | CTR now vs best | Real? | Frequency | Days to half | Spend, last 7 days |
|---|---|---|---|---|---|---|

### Replace first
1. **{Ad}**: {why, with numbers}. Have its replacement live by {date}.

### Brief for new ads
- What the winners share: ...
- Make: {3 ideas, one line each}

### Needs your yes
Reply with the numbers you approve. Nothing is paused until you do.
```
