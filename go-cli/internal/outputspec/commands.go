package outputspec

// triageRowFields are the breakdown's own fields that report losers and
// report winners keep (triageFigures in cmd/report_optimize.go).
var triageRowFields = []string{"id", "name", "total_clicks", "total_leads", "total_cost", "total_net", "avg_cpc"}

// Commands is the hand-kept half: each command with the operation whose
// answer it prints, and what the command itself adds.
var Commands = []Command{
	{Path: "p202 analytics", Operation: "reportBreakdown", Omit: []string{"goals"},
		Beside: []string{"breakdown", "available_breakdowns", "truncated", "limit", "offset", "currency", "other_currencies", "spend_ledger"},
		Note: "With --split-at, only meta is beside data, and a row has id, name and, for clicks, conversions and revenue alike, " +
			"clicks_before, clicks_after, clicks_change and clicks_change_pct, and the same per day (clicks_per_day_before, …). " +
			"A row that also earned in another currency has other_currencies_before and other_currencies_after, and null revenue changes."},
	{Path: "p202 attribution breakdown", Operation: "attributionBreakdown"},
	{Path: "p202 attribution journey", Operation: "attributionConversionJourney"},
	{Path: "p202 attribution journeys", Operation: "attributionJourneyMetrics"},
	{Path: "p202 dashboard", Operation: "reportSummary",
		Beside: []string{"other_currencies", "unmatched_conversions", "spend_ledger"}, Note: multiProfileNote},
	{Path: "p202 ltv breakdown", Operation: "ltvBreakdown",
		Note: "--by product rows have sku, orders, units and avg_revenue_per_customer; the others have avg_ltv, total_orders, spend, cac and ltv_cac."},
	{Path: "p202 ltv customers", Operation: "ltvListCustomers",
		Note: "With a customer id, data is that one customer in full."},
	{Path: "p202 ltv summary", Operation: "ltvSummary"},
	{Path: "p202 report breakdown", Operation: "reportBreakdown"},
	{Path: "p202 report breakeven", Operation: "reportBreakdown", Omit: []string{"goals"},
		Beside: []string{"truncated", "limit", "offset", "currency", "other_currencies"},
		Add: []Field{
			{Name: "click_conv_rate", Type: "number", Description: "Percentage, total_leads / total_clicks × 100: the rate breakeven_cpc uses"},
			{Name: "breakeven_cpc", Type: "number", Description: "The most a click can cost without a loss: the payout × total_leads / total_clicks, or --max-cpc"},
			{Name: "margin", Type: "number", Description: "breakeven_cpc less the cost per click"},
			{Name: "verdict", Type: "string", Description: "PROFITABLE, OVER-BID, NO-CONVERT (cost and no conversions), NO-COST (conversions and no cost) or NO-DATA"},
		}},
	{Path: "p202 report crosstab", Operation: "reportBreakdown", Only: []string{}, Beside: []string{"truncated"},
		Add: []Field{
			{Name: "<--rows>", Type: "string", Nullable: true, Description: "The row's name, under the --rows dimension's own name (campaign, ppc_account, …)"},
			{Name: "<--cols value>", Type: "number", Description: "One key for each value of the --cols dimension, by its name: the row's --metric there, absent where it has no traffic"},
		}, Note: "cells_in_other_currencies, beside data where there are any, lists the cells that also earned in another currency: row, col and other_currencies."},
	{Path: "p202 report daypart", Operation: "reportDaypart"},
	{Path: "p202 report groups", Operation: "reportGroups",
		Note: "--ndjson, --csv and the table flatten the tree: a line per group with group, level and path in place of children, and the totals last."},
	{Path: "p202 report losers", Operation: "reportBreakdown", Only: triageRowFields, Beside: []string{"truncated"},
		Add: append(triageFields("CUT, or TEST when the row starts sales another row closes"),
			Field{Name: "sure_over_target", Type: "integer", Nullable: true, Description: "Percent, to 99: how sure the waste model is that the true cost per conversion is above break-even; null on a row it did not judge, absent when the odds could not be read"})},
	{Path: "p202 report summary", Operation: "reportSummary",
		Note: "window and previous come with --compare previous: previous.data holds the same fields for the window before. " + multiProfileNote},
	{Path: "p202 report timeseries", Operation: "reportTimeseries"},
	{Path: "p202 report weekpart", Operation: "reportWeekpart"},
	{Path: "p202 report winners", Operation: "reportBreakdown", Only: triageRowFields, Beside: []string{"truncated"},
		Add: triageFields("SCALE, or CLOSER when the row loses money under first touch")},
	{Path: "p202 user apikey create", Operation: "createApiKey"},
}

const multiProfileNote = "With --profiles, --group or --all-profiles, data[] has a row for each profile, named in profile, and a TOTAL row; " +
	"beside it are profiles, aggregated (the total), errors, meta and, where the money is in several currencies, totals_by_currency."

// triageFields are what `report losers` and `report winners` add to a row.
func triageFields(buckets string) []Field {
	return []Field{
		{Name: "bucket", Type: "string", Description: "The verdict: " + buckets},
		{Name: "reason", Type: "string", Description: "The verdict in words, with the figures behind it"},
		{Name: "payout", Type: "number", Description: "--payout, with it only"},
		{Name: "payout_net", Type: "number", Description: "With --payout only: sales × payout less total_cost, which the rows are judged and sorted on"},
		{Name: "sales", Type: "number", Description: "With --payout only: the row's sales by the Last touch model, where one click can have several"},
		{Name: "assisted_conversions", Type: "integer", Description: "Sales the row had a click in and another row closed; absent without the attribution check"},
		{Name: "first_touch_roi", Type: "number", Description: "Percentage: ROI under the first-touch model; absent without the attribution check, without cost, or where part of the revenue is in another currency"},
		{Name: "first_touch_roi_at_least", Type: "number", Description: "In place of first_touch_roi where the revenue in the account's currency covers the cost and more is in another currency: that part's ROI"},
		{Name: "attribution_checked", Type: "boolean", Description: "false on a row the attribution check could not reach, or whose first-touch ROI is not known in one currency; absent otherwise"},
	}
}
