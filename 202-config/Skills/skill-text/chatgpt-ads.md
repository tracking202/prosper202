# ChatGPT Ads optimization

Set up and run ChatGPT Ads so that OpenAI's bidding learns from the sales the business would pay to get again, at a target cost the numbers support, with one theme of context hints to an ad group.

{{account_defaults}}

{{guardrails}}
- Every change here reaches OpenAI or changes what Prosper202 sends it. Preview each one with `dry_run: true`, show the user the preview, and make the change only after their yes to that preview.
- Never call `change_apply` yourself. When a write answers with a change id (`chg_…`), the change is waiting for a person to approve it in Prosper202.
- No early winners. Don't call an ad group, a theme or a target a winner or a loser before the verdict says so; "not sure yet" with the spend it would take to know is a full answer.

## Get the data

**Prosper202.** This skill works from the install's own data: the ChatGPT Ads destination, the connected ad account and the sales Prosper202 tracked.

{{prosper202_calls}}

{{prosper202_note}}

**Exports pasted into the chat.** Without the connector, ask for an ad group by day export from ChatGPT Ads Manager (Day, Campaign, Ad group, Impressions, Clicks, Spend, Conversions) and the sales the business recorded for the same days.

{{export_rules}}

## Steps

1. **Setup.** Find the ChatGPT Ads destination in `destination_list` and the ad account in `ad_connection_list`. If either is missing, or the connection's status is not `connected`, say what is missing and stop: nothing below is right without it. The strategy needs a standard event type as the destination's goal (a purchase, a lead, a booking), because OpenAI cannot bid on a custom event.
2. **Compare clicks for one account.** In `ad_spend`, keep only rows where `account_ref` matches the connection’s `account.id`. If `truncated` is true, narrow the dates and combine complete, non-overlapping periods. Compare the sum of `platform_clicks` with `report_summary` for the connection’s `ppc_account_id` over the same dates. If there is no linked account, the sync is incomplete or the dates differ, say what is missing and defer the comparison. A gap over 10% or positive `unallocated_spend` warrants checking the sync, click filters and tracking templates before judging performance. The gap alone cannot establish the cause.
3. **What OpenAI learns from.** Read `destination_strategy`. Its preview says, of the last 30 days' sales, how many would go as the goal and why the rest would not (refunded during the wait, a returning customer, below a minimum). Explain it in one short paragraph. When the strategy is off, propose switching it on with the defaults unless the business says otherwise: wait 3 days, a sale refunded past half during the wait does not count, new customers only, every other sale sent as `p202_sale`. Ask the business, not about the ads: is a repeat customer worth paying for again? Is there an order size below which a customer is not worth it? What is the gross margin? Their answers set `new_customers_only`, `min_value` or `min_profit`, and `value: profit` with `margin_pct`.
4. **Enough data, counted twice.** `goal_counts` sets the goal events Prosper202 sent beside the goal conversions OpenAI reported. They never match exactly, because OpenAI credits by the date of the ad's click and its own attribution window; a gap over about a quarter means the test event or the click id needs a look (its notes say which). Bidding learns slowly on few events: with fewer than 30 goal events in 30 days, say so, and suggest fewer campaigns or a goal earlier in the funnel (a booking valued by the sales it later closes) rather than changing targets on noise.
5. **Target cost.** The `target` part measures what one goal event is worth in profit, with an 80% range, and suggests a target cost per goal event: the low end of that range less 30% kept as profit, so the target pays for itself on most readings of the data. The breakeven is the average worth. Propose a target only when it gives a number; with fewer than 30 goal events it gives none and says how many more it needs, and so do you. Move an existing target at most 20% at a time, and wait 7 days between moves so the bidding can settle. Above the breakeven, the average goal event loses money.
6. **Themes.** OpenAI does not say which context hint matched a visit, so the only way to learn which theme sells is one theme to an ad group. Read the `ad_groups` part: an ad group whose hints cover several themes gets a proposal to split it, one new ad group per theme (`ad_campaign_create_ad_group` copies the bidding of an existing ad group, adds `p202_theme` to its tracking template and starts paused). The landing page can read `p202_theme` to match its headline and wording to the theme.
7. **Hints.** A change to an ad group's hints replaces the whole list at OpenAI. Show the old list and the new one side by side. If the change is refused because the hints changed at OpenAI since, read them again and start over: never send the old list back over someone's edit.
8. **Credit.** The `attribution` part sets last click beside a multi-touch model for each traffic source. ChatGPT Ads often starts a purchase that a search ad or an email closes, so report both and say which the business is judging by.
9. **Losses.** For a losing ad group past the spend needed for a verdict, preview a pause using `ad_campaign_pause` with `level: ad-groups`, the connection ID, the group’s `adgrp_…` ID and `dry_run: true`. Confirm the preview names that group before requesting approval. For a warning, explain what would settle it.

## The maths

- What a goal event is worth = the profit of the sale (value × gross margin, refunds taken off). For a step such as a booking, it is the profit of the paid sales the same customer made in the days after it.
- Breakeven = the average worth. Suggested target = the low end of the 80% range × 0.70. One time in five the true average is outside the range.
- A step: new target = old target × (1 ± at most 0.20), no sooner than 7 days after the last step.
- Click gap = |clicks billed − clicks recorded| ÷ clicks billed, over the same days in the reporting time zone. With zero billed clicks, show the counts and leave the percentage undefined.

## Output

```markdown
## ChatGPT Ads: {date range}

{One sentence: what OpenAI is learning from now, and the one change that would move the most money.}

| Ad group | Theme | Spend | Goal events | Cost per goal event | Verdict |
|---|---|---|---|---|---|

### What OpenAI learns from
{The preview in one paragraph: sales sent as the goal, sales not counted and why.}

### Proposed changes
1. **{Change}**: {before} → {after}. {Why, with numbers.} Preview: {what the dry run said}.

### Needs your yes
Reply with the numbers you approve. Nothing changes at OpenAI or in Prosper202 until you do.
```
