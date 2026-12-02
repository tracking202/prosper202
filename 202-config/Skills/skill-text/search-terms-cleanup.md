# Search terms cleanup

Turn a search terms report into a short negative keyword list that is safe to add, and a list of queries worth adding as keywords.

{{account_defaults}}

{{guardrails}}
- Never add a negative that would block a query that converted, and never add the brand's own name or product names as negatives.

## Get the data

**Exports pasted into the chat.** A search terms report for the last 30 to 90 days, with Search term, Match type, Campaign, Ad group, Keyword, Cost, Clicks, Impressions, Conversions and, if there is one, Conversion value. A longer range gives the tests more to go on.

{{export_rules}}

**Prosper202.** Prosper202 keeps the keyword each tracking link passes (often the keyword bid on, depending on the traffic source's macro), with the sales it brought.

{{prosper202_calls}}
- Set this beside the platform's search terms: a term the platform counts as converting with no sale in Prosper202 deserves a second look.

{{prosper202_note}}

## Steps

1. **Tidy.** Lower-case and trim every term, and merge the same term across ad groups, keeping where each ran.
2. **Single terms.** Score each by the tests below: wasted (no conversions, too much spend), poor (too few conversions for the spend), fine, or a winner.
3. **Repeated words.** Split every term into its 1, 2 and 3 word pieces, and add up cost, clicks and conversions for each piece across all terms. A piece with real spend and no conversions anywhere (jobs, free, salary, login, or near me for a business that only sells online) is a candidate phrase negative.
4. **Safety check.** For each proposed negative, list every term it would block and add up their conversions. Drop any negative that blocks a term that converted, or narrow it to exact match.
5. **Match type and level.** One bad query: exact match. A bad word or phrase across many queries: phrase match. Wrong for the whole account: an account-level or shared list; wrong for one campaign: campaign level. Negatives do not cover close variants, synonyms, or singular and plural forms, so list each form you need (Google Ads help, "About negative keywords").
6. **Winners.** Terms that convert but are not keywords yet, beating the target on 3 or more conversions: propose them as exact match keywords in the ad group they came from.
7. **What people meant.** Group the rest by intent (research, competitor, support, jobs, comparing prices) and say which groups to watch, with no negatives yet.

## The maths

- Expected conversions for a term or piece: λ = its spend ÷ target cost per conversion (or the account's average).
- Wasted: no conversions and λ ≥ 3, so an average term would have converted at least once with 95% probability.
- Poor: k conversions with P(X ≤ k | λ) ≤ 10%, and a cost per conversion at least 1.5 times the target.
- Spend blocked a month = cost of the blocked terms × 30 ÷ days in the report. Conversions blocked must be 0.
- Say what this frees: spend blocked a month, and its share of all spend.

## Output

```markdown
## Search terms cleanup: {date range}

{N} terms, {spend}. The negatives below would stop about {amount} a month of spend that brought no conversions.

### Negatives to add
| Negative | Match | Level | Terms blocked | Spend blocked | Conversions blocked |
|---|---|---|---|---|---|

Ready to paste, by level:
- Campaign "{name}": {one per line}

### Queries to add as keywords
| Search term | Ad group | Conversions | Cost per conversion |
|---|---|---|---|

### Watch, don't block yet
- {pattern}: {why}

### Needs your yes
Reply with the numbers you approve. Nothing is added until you do.
```
