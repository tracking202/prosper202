package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"math"
	"net/http"
	"sort"
	"strconv"
	"strings"

	"p202/internal/api"
	"p202/internal/output"

	"github.com/spf13/cobra"
)

// toFloat coerces an API value (number or numeric string) to float64. Missing,
// unparseable and non-finite values are 0, so NaN/Inf never reach json.Marshal.
func toFloat(v interface{}) float64 {
	f, err := parseFiniteFloat(v)
	if err != nil {
		return 0
	}
	return f
}

// parseFiniteFloat is toFloat for values that must be numbers: missing,
// unparseable and non-finite (NaN, ±Inf) values are errors.
func parseFiniteFloat(v interface{}) (float64, error) {
	var f float64
	switch x := v.(type) {
	case float64:
		f = x
	case int:
		f = float64(x)
	case string:
		p, err := strconv.ParseFloat(x, 64)
		if err != nil {
			return 0, fmt.Errorf("not a number: %q", x)
		}
		f = p
	case nil:
		return 0, errors.New("missing")
	default:
		return 0, fmt.Errorf("not a number: %v", v)
	}
	if math.IsNaN(f) || math.IsInf(f, 0) {
		return 0, fmt.Errorf("not a finite number: %v", v)
	}
	return f, nil
}

// campaignIDError refuses an --aff-campaign-id that is not an internal id:
// it goes into the campaigns/<id> path (fetchCampaignPayout).
func campaignIDError(id string) error {
	return validationError("--aff-campaign-id must be a campaign's internal id (digits), not %q", id).
		WithHint("`p202 campaign list` shows the internal ids.")
}

// fetchCampaignPayout returns the default payout for a campaign (internal id): a JSON number, or a numeric string from
// a server before 1.9.77. A payout it cannot read is an error, never 0, which would price every click as worthless.
// A server that says features.report_payout answers it under the reports' rules (GET reports/payout), which a role
// with campaign data but not Setup (Campaign optimizer) may read; an older one only as the Setup record
// (GET campaigns/<id>).
func fetchCampaignPayout(c *api.Client, campaignID string) (float64, error) {
	if !isAllDigits(campaignID) {
		return 0, campaignIDError(campaignID)
	}
	path, params := "campaigns/"+campaignID, map[string]string(nil)
	shown := "GET campaigns/" + campaignID
	inspect := fmt.Sprintf("`p202 campaign get %s --json` shows what it sent; check the server with `p202 system health`.", campaignID)
	viaReports := c.SupportsCapability("features", "report_payout")
	if viaReports {
		path, params = "reports/payout", map[string]string{"aff_campaign_id": campaignID}
		shown = "GET reports/payout?aff_campaign_id=" + campaignID
		inspect = "Check the server with `p202 system health`."
	}
	data, err := lookupGet(c)(path, params)
	if err != nil {
		err = fmt.Errorf("reading campaign %s's payout: %w", campaignID, err)
		var apiErr *api.APIError
		if errors.As(err, &apiErr) && apiErr.Status == http.StatusNotFound {
			if viaReports {
				return 0, withHint(err, "This account has no campaign %s (or it is deleted): `p202 report breakdown --breakdown campaign` lists the internal ids of the campaigns with traffic, and `p202 campaign list` every one, for a role with Setup.", campaignID)
			}
			return 0, withHint(err, "This account has no campaign %s (or it is deleted): `p202 campaign list` shows the internal ids.", campaignID)
		}
		if !viaReports && errors.As(err, &apiErr) && apiErr.Status == http.StatusForbidden &&
			strings.Contains(apiErr.Message, "'access_to_setup_section'") {
			return 0, withHint(err, "%s", "This server reads a payout only from Setup's campaign record: upgrade Prosper202 to 1.9.80 or later, "+
				"which lets a role with campaign data read it; or give the payout with --payout (or the target with --max-cpc) where the command takes it; "+
				"or have an admin grant a role with access_to_setup_section: `p202 user role list`, then `p202 user role assign <user_id> <role_id>`.")
		}
		return 0, err
	}
	if viaReports {
		if err := refuseMaskedFigures(data, "This command"); err != nil {
			return 0, err
		}
	}
	var resp struct {
		Data map[string]interface{} `json:"data"`
	}
	var payout float64
	var why string
	if err = json.Unmarshal(data, &resp); err != nil {
		why = err.Error()
	} else if resp.Data == nil {
		why = "it has no data object"
	} else if v := resp.Data["aff_campaign_payout"]; v == nil {
		why = "it has no aff_campaign_payout" // the column is NOT NULL: absent or null is not a campaign record
	} else if payout, err = parseFiniteFloat(v); err != nil {
		why = "aff_campaign_payout is " + err.Error()
	}
	if why != "" {
		return 0, &CLIError{Category: "server", ExitCode: ExitServer, Cause: err,
			Message: fmt.Sprintf("the server's answer to %s has no payout to read (%s)", shown, why),
			Hint:    inspect}
	}
	return payout, nil
}

// breakdownReadRows bounds what a command that ranks, sums or picks breakdown rows reads: ten pages, each a full
// aggregation on the server. Past it the command says its answer covers these rows.
const breakdownReadRows = 5000

// breakdownAnswer is what the rankings read of a reports/breakdown answer.
type breakdownAnswer struct {
	Data      *[]map[string]interface{} `json:"data"`
	Truncated *bool                     `json:"truncated"`
	Limit     *int                      `json:"limit"`
	Offset    *int                      `json:"offset"`
}

// decodeBreakdown reads a reports/breakdown answer. No data list is not an empty breakdown: read as one, a
// proxy's answer ranked nothing and said nothing.
func decodeBreakdown(data []byte) (breakdownAnswer, error) {
	var resp breakdownAnswer
	if err := json.Unmarshal(data, &resp); err != nil || resp.Data == nil {
		why := "it has no data list"
		if err != nil {
			why = err.Error()
		}
		return resp, &CLIError{Category: "server", ExitCode: ExitServer, Cause: err,
			Message: fmt.Sprintf("the server's answer to GET reports/breakdown is not a breakdown (%s)", why),
			Hint:    "Check the server with `p202 system health`; `p202 report breakdown --json` shows what it sent."}
	}
	return resp, nil
}

// fetchBreakdownRows reads a breakdown's rows in the server's order, page after page, until it has want of them or
// none remain; truncated says rows remain after those returned. A request asks for one row more than it still needs,
// which answers that on a server from before `truncated` too.
func fetchBreakdownRows(c *api.Client, params map[string]string, want int) ([]map[string]interface{}, bool, error) {
	var all []map[string]interface{}
	seen := map[string]bool{}
	for offset := 0; ; {
		limit := min(breakdownPageSize, want-len(all)+1)
		page := make(map[string]string, len(params)+2)
		for k, v := range params {
			page[k] = v
		}
		page["limit"], page["offset"] = strconv.Itoa(limit), strconv.Itoa(offset)
		data, err := c.Get("reports/breakdown", page)
		if err != nil {
			return nil, false, err
		}
		// Every caller ranks or sums these rows.
		if err := refuseMaskedFigures(data, "This command"); err != nil {
			return nil, false, err
		}
		resp, err := decodeBreakdown(data)
		if err != nil {
			return nil, false, err
		}
		got := *resp.Data
		added := 0
		for _, r := range got {
			// New traffic can move a row onto the next page; read twice, it counts once.
			if id := scalarString(r["id"]); id != "" {
				if seen[id] {
					continue
				}
				seen[id] = true
			}
			all = append(all, r)
			added++
		}
		more := len(got) == limit
		if resp.Truncated != nil {
			more = *resp.Truncated
		}
		switch {
		case len(all) > want:
			return all[:want], true, nil
		case !more:
			return all, false, nil
		case len(all) == want && resp.Truncated != nil:
			return all, true, nil
		case added == 0:
			return nil, false, withHint(fmt.Errorf("reading reports/breakdown: the page at offset %d held only rows already read", offset),
				"The server keeps returning the same rows; retry, and if it persists check the API version with `p202 system version` and the server logs.")
		}
		offset += len(got)
	}
}

// coversFirstRowsNote is the note of a command whose answer was computed from the first breakdownReadRows rows
// (fetchBreakdownRows said rows remain): which rows it covers and how to read them all.
func coversFirstRowsNote(dimension, order string) string {
	return fmt.Sprintf("Note: this answer covers the first %d %s rows (%s); the breakdown has more. "+
		"Narrow the window (--period, --time-from/--time-to) or add a filter to cover every row.",
		breakdownReadRows, dimension, order)
}

// pageJSON is rows as a command's answer, with what the breakdown said about the rows after them.
// A row JSON cannot carry (a figure that is not a finite number) is the command's error; printed instead, the command
// printed nothing and exited 0.
func pageJSON(rows []map[string]interface{}, page map[string]interface{}) ([]byte, error) {
	out := map[string]interface{}{"data": rows}
	for k, v := range page {
		out[k] = v
	}
	b, err := json.Marshal(out)
	if err != nil {
		return nil, &CLIError{Category: "server", ExitCode: ExitServer, Cause: err,
			Message: fmt.Sprintf("the rows could not be encoded as JSON (%v)", err),
			Hint:    "JSON carries only finite numbers, and a figure the server sent is out of range, or too large to compute with. Check the server with `p202 system health`."}
	}
	return b, nil
}

// enrichBreakeven adds click_conv_rate, breakeven_cpc, margin and a verdict to each row, and changes none of the
// server's figures, so a row reads as `report breakdown`'s row for the same traffic does. It wrote leads ÷ clicks over
// conv_rate, which the server computes as leads ÷ click-throughs: a landing page's keyword at 50% there read 25% here.
// A click is what the traffic costs, so break-even prices one: breakeven_cpc = payout × leads ÷ clicks (the
// click_conv_rate, as a percentage), margin = breakeven_cpc − cost ÷ clicks. When targetCPC > 0 it overrides the
// payout-derived breakeven.
func enrichBreakeven(rows []map[string]interface{}, payout, targetCPC float64) {
	for _, r := range rows {
		clicks := toFloat(r["total_clicks"])
		leads := toFloat(r["total_leads"])
		cost := toFloat(r["total_cost"])
		leadsPerClick := 0.0
		avgCPC := 0.0
		if clicks > 0 {
			leadsPerClick = leads / clicks
			avgCPC = cost / clicks
		}
		be := payout * leadsPerClick
		if targetCPC > 0 {
			be = targetCPC
		}
		margin := be - avgCPC
		r["click_conv_rate"] = round(leadsPerClick*100, 4)
		r["breakeven_cpc"] = round(be, 4)
		r["margin"] = round(margin, 4)
		r["verdict"] = breakevenVerdict(leads, cost, margin)
	}
}

func breakevenVerdict(leads, cost, margin float64) string {
	if leads == 0 {
		if cost > 0 {
			return "NO-CONVERT"
		}
		return "NO-DATA"
	}
	if cost <= 0 {
		// Sales on clicks with no recorded cost say nothing about the margin.
		return "NO-COST"
	}
	if margin >= 0 {
		return "PROFITABLE"
	}
	return "OVER-BID"
}

// round rounds to the given number of decimal places, half away from zero.
// It delegates to math.Round rather than casting through int64: that cast is
// undefined in Go once f*10^places exceeds the int64 range, and it turned NaN or
// an infinity into an arbitrary finite number instead of preserving it.
func round(f float64, places int) float64 {
	if math.IsNaN(f) || math.IsInf(f, 0) {
		return f
	}
	p := math.Pow(10, float64(places))
	return math.Round(f*p) / p
}

// rowsToJSON encodes rows as pageJSON does, with nothing beside them.
func rowsToJSON(rows []map[string]interface{}) ([]byte, error) {
	return pageJSON(rows, nil)
}

// renderRows prints rows as rowsToJSON encodes them, or returns its error having printed nothing.
func renderRows(rows []map[string]interface{}) error {
	out, err := rowsToJSON(rows)
	if err != nil {
		return err
	}
	return render(out)
}

// breakdownFiguresHint is the next step when a ranking's figures cannot be encoded.
const breakdownFiguresHint = "A figure in the server's breakdown is out of range; `p202 report breakdown --json` with the same flags shows what it sent."

var reportBreakevenCmd = &cobra.Command{
	Use:   "breakeven",
	Short: "Break-even CPC per row: max biddable click price (payout × conversion rate)",
	Long: "Computes the maximum profitable cost-per-click for each breakdown row.\n" +
		"breakeven_cpc = campaign payout × (conversions / clicks); margin = breakeven_cpc − avg_cpc.\n" +
		"click_conv_rate is conversions / clicks × 100, the rate breakeven_cpc uses; every other figure is the\n" +
		"breakdown's, unchanged (conv_rate is conversions / click-throughs, which differs on landing-page traffic).\n" +
		"Requires --aff-campaign-id (the INTERNAL id from `campaign list`) to read the payout; a payout that\n" +
		"cannot be read fails the command, never reads as 0.\n\n" +
		"One page, as in `report breakdown` (--limit, --offset), ranked by margin; truncated: true says rows remain.",
	RunE: func(cmd *cobra.Command, args []string) error {
		campaignID, _ := cmd.Flags().GetString("aff_campaign_id")
		if campaignID == "" {
			return validationError("--aff-campaign-id is required (the internal id from `campaign list`)")
		}
		if !isAllDigits(campaignID) {
			return campaignIDError(campaignID)
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		maxCPC, _ := cmd.Flags().GetFloat64("max-cpc")

		payout := maxCPC // if max-cpc set, payout isn't needed for the target
		if maxCPC <= 0 {
			payout, err = fetchCampaignPayout(c, campaignID)
			if err != nil {
				return err
			}
		}

		params := collectReportParams(cmd)
		breakdown, _ := cmd.Flags().GetString("breakdown")
		if breakdown == "" {
			breakdown = "keyword"
		}
		params["breakdown"] = resolveDimension(breakdown)
		for _, f := range []string{"limit", "offset"} {
			if v := getStringFlagOrDefault(cmd, "report", f); v != "" {
				params[f] = v
			}
		}

		// One page, as `report breakdown` reads it: the answer is a row per row, so it pages like one.
		data, err := c.Get("reports/breakdown", params)
		if err != nil {
			return err
		}
		if err := refuseMaskedFigures(data, "This command"); err != nil {
			return err
		}
		resp, err := decodeBreakdown(data)
		if err != nil {
			return err
		}
		rows := *resp.Data
		enrichBreakeven(rows, payout, maxCPC)
		sortRowsBy(rows, "margin", true) // worst margin first
		page := map[string]interface{}{}
		if resp.Truncated != nil {
			page["truncated"] = *resp.Truncated
		}
		if resp.Limit != nil {
			page["limit"] = *resp.Limit
		}
		if resp.Offset != nil {
			page["offset"] = *resp.Offset
		}
		var money map[string]interface{}
		if err := json.Unmarshal(data, &money); err != nil {
			return fmt.Errorf("parsing the breakdown: %w", err)
		}
		for _, f := range []string{summaryCurrencyField, summaryOtherCurrenciesField} {
			if v, ok := money[f]; ok {
				page[f] = v
			}
		}
		out, err := pageJSON(rows, page)
		if err != nil {
			return withHint(err, "%s", breakdownFiguresHint)
		}
		if err := render(out); err != nil {
			return err
		}
		noteForPeople(cmd, breakdownMoreRowsNote(data, params, ", most clicks first (each page ranked by margin)"))
		return nil
	},
}

// attributionGroupBy maps a classic breakdown dimension to the attribution report's group_by whose row keys are the
// same ids (ReportsController's dimension id == AttributionReports' key). Device is left out: the classic report keys
// it by device model, the attribution report by device type.
var attributionGroupBy = map[string]string{
	"campaign":     "campaign",
	"ppc_account":  "traffic_source",
	"landing_page": "landing_page",
	"keyword":      "keyword",
	"country":      "country",
}

// starterCheck is attribution credit per row id, for keeping rows that start sales out of `report losers`' CUT list.
// The classic report counts a sale only for the click right before it, so a source that brings buyers in and rarely
// gets that final click looks like a loser there.
type starterCheck struct {
	model      string // the first-touch model's name; empty when the account has none (assists only)
	minAssists int64
	byKey      map[string]map[string]interface{}
	partial    bool    // only the first rows could be read (a server without offset paging)
	payout     float64 // --payout: values each attributed conversion at this instead of its recorded revenue
	salesModel string  // the Last touch model whose credits (compare_attributed_conversions) count each row's sales
	unread     int     // rows whose first-touch ROI is not known, their credited revenue being in two currencies
}

// salesNote is printed when --payout could only value each converted click as one sale.
const salesNote = "--payout valued each converted click as one sale (the classic report's count), so a click with several sales was undervalued"

// activeModelOfType returns the first active model of a type whose credits are current, or, when the only one is
// still being recomputed, its name in pending.
func activeModelOfType(c *api.Client, modelType string) (id, name, pending string, err error) {
	data, err := c.Get("attribution/models", map[string]string{"type": modelType})
	if err != nil {
		return "", "", "", err
	}
	var resp struct {
		Data []map[string]interface{} `json:"data"`
	}
	if err := json.Unmarshal(data, &resp); err != nil {
		return "", "", "", err
	}
	for _, m := range resp.Data {
		if fmt.Sprint(m["status"]) != "active" || (m["model_type"] != nil && fmt.Sprint(m["model_type"]) != modelType) {
			continue
		}
		if m["recompute_pending"] == true {
			pending = fmt.Sprint(m["model_name"])
			continue
		}
		return fmt.Sprint(m["model_id"]), fmt.Sprint(m["model_name"]), "", nil
	}
	return "", "", pending, nil
}

// firstTouchROI is a row's ROI under the first-touch model, in percent: the server's (recorded revenue against cost),
// or with --payout, attributed conversions × payout against cost, so it values a sale as the classic rows do. ok is
// false when the server sends roi null: the row had no cost in the range, or its revenue is in two currencies.
func (c *starterCheck) firstTouchROI(a map[string]interface{}) (roi float64, ok bool) {
	if c.payout > 0 {
		cost := toFloat(a["cost"])
		if cost <= 0 {
			return 0, false
		}
		return round((toFloat(a["attributed_conversions"])*c.payout-cost)/cost*100, 2), true
	}
	if a["roi"] == nil {
		return 0, false
	}
	return toFloat(a["roi"]), true
}

// roiInTwoCurrencies says whether the row's first-touch ROI is null because part of the revenue credited to it is in
// another currency, which is no answer to whether it pays; null without cost is not that. --payout needs no revenue.
func (c *starterCheck) roiInTwoCurrencies(a map[string]interface{}) bool {
	if c.model == "" || c.payout > 0 || a["roi"] != nil {
		return false
	}
	others, _ := a["other_currencies"].([]interface{})
	for _, o := range others {
		if other, ok := o.(map[string]interface{}); ok && toFloat(other["attributed_revenue"]) != 0 {
			return true
		}
	}
	return false
}

// ownCurrencyROI is the ROI, in percent, of a row's first-touch revenue in the account's own currency alone, for a row
// whose ROI is null because other revenue credited to it is in another currency (roiInTwoCurrencies). None of that is
// lost money, so the true ROI is at least this: a row that covers its cost here covers it whatever the rest is worth.
// ok is false when it does not cover it, or when an amount in another currency is negative, and then nothing is known.
func (c *starterCheck) ownCurrencyROI(a map[string]interface{}) (roi float64, ok bool) {
	cost, revenue := toFloat(a["cost"]), toFloat(a["attributed_revenue"])
	if !c.roiInTwoCurrencies(a) || cost <= 0 || revenue < cost {
		return 0, false
	}
	others, _ := a["other_currencies"].([]interface{})
	for _, o := range others {
		if other, isRow := o.(map[string]interface{}); !isRow || toFloat(other["attributed_revenue"]) < 0 {
			return 0, false
		}
	}
	return round((revenue-cost)/cost*100, 2), true
}

// inOwnCurrency is how a row names ownCurrencyROI.
func (c *starterCheck) inOwnCurrency(a map[string]interface{}, roi float64) string {
	return fmt.Sprintf("%s ROI at least %+.1f%%, from its revenue in %v alone; it was credited more in another currency", c.model, roi, a["currency"])
}

// markUnchecked is what a row says when its ROI could not be read from revenue in two currencies.
func (c *starterCheck) markUnchecked(row map[string]interface{}) {
	c.unread++
	row["attribution_checked"] = false
	row["reason"] = fmt.Sprintf("%s (attribution not checked: part of the revenue %s credits it with is in another currency, so its ROI is not known)",
		row["reason"], c.model)
}

// filterDimension is the breakdown each report filter (reportFilterFlags) narrows to, "" for none. The attribution report
// takes no filters, so its rows match the classic ones only when the filter is the breakdown itself (the same keys,
// account-wide either way). Every report filter is listed: one missing here would leave the check comparing filtered
// classic rows with unfiltered credit — --show real, --keyword or --device-type narrows the classic rows only.
var filterDimension = map[string]string{
	"aff_campaign_id": "campaign", "ppc_account_id": "ppc_account", "landing_page_id": "landing_page",
	"country_id": "country", "aff_network_id": "", "ppc_network_id": "",
	"text_ad_id": "", "region_id": "", "isp_id": "", "browser_id": "", "platform_id": "", "device_type": "",
	"method_of_promotion": "", "show": "", "keyword": "", "ip": "", "referer": "", "publisher_id": "",
	"agent_id": "", "agent_kind": "", "chatgpt": "",
}

// loadAttributionCheck fetches the attribution breakdown rows for keys (the ids of the classic rows being checked) over
// the same dimension and range, under a first-touch model when there is a usable one. It is shared by `losers`
// (needFirstTouch false: assists don't depend on the model, so the check still runs without one) and `winners`
// (needFirstTouch true: a closer only shows as a first-touch loss, so without a usable First touch model the check is
// skipped). override is the validated --first-touch-model (firstTouchOverride runs before any report is read). When
// the check can't run it returns nil and a note saying why.
func loadAttributionCheck(c *api.Client, cmd *cobra.Command, dimension string, params map[string]string, needFirstTouch bool, override overrideModel, keys []string, countSales bool) (*starterCheck, []string) {
	groupBy, ok := attributionGroupBy[dimension]
	if !ok {
		return nil, []string{fmt.Sprintf("attribution check skipped: the attribution report has no %s breakdown", dimension)}
	}
	// The classic report treats a bound of "0" as unset (PHP empty()), so the check does too.
	bound := func(k string) string {
		if params[k] == "0" {
			return ""
		}
		return params[k]
	}
	// The classic report applies both a period and a time range (their overlap); the attribution report takes one,
	// so a mixed range (often a configured default period plus explicit times) can't be mirrored.
	if params["period"] != "" && (bound("time_from") != "" || bound("time_to") != "") {
		return nil, []string{"attribution check skipped: --period and --time-from/--time-to are both set (perhaps a configured " +
			"default period), and the attribution report takes one range. Pass only one to check attribution"}
	}
	// A filter other than the breakdown itself would compare campaign-scoped rows with account-wide credit, so a row
	// could be rescued by sales elsewhere (or kept CUT by losses elsewhere): don't reclassify at all.
	for _, f := range reportFilterFlags {
		// "" and an id of 0 filter nothing, and neither does show=all (ReportFilter).
		if v := params[f]; v == "" || v == "0" || (f == "show" && v == "all") {
			continue
		}
		if filterDimension[f] != dimension {
			hint := "Drop the filter to check attribution"
			if filterDimension[f] != "" {
				hint += ", or break down by " + filterDimension[f] + " instead"
			}
			return nil, []string{"attribution check skipped: the attribution report can't be filtered by --" + strings.ReplaceAll(f, "_", "-") +
				", so its numbers wouldn't match these rows. " + hint}
		}
	}
	var minAssists int64
	if cmd.Flags().Lookup("min-assists") != nil {
		minAssists, _ = cmd.Flags().GetInt64("min-assists")
	}
	var notes []string
	modelID, modelName := override.id, override.name
	if modelID != "" {
		if override.pending {
			notes = append(notes, fmt.Sprintf("First touch model %s (%s) is still being recomputed, so its ROI wasn't used", modelID, modelName))
			modelID, modelName = "", ""
		}
	} else {
		data, err := c.Get("attribution/models", map[string]string{"type": "first_touch"})
		if err != nil {
			return nil, []string{"attribution check skipped: " + err.Error()}
		}
		var resp struct {
			Data []map[string]interface{} `json:"data"`
		}
		if json.Unmarshal(data, &resp) == nil {
			pending := ""
			for _, m := range resp.Data {
				if fmt.Sprint(m["status"]) != "active" {
					continue
				}
				// Credits are absent or stale until the worker finishes recomputing a new or edited model.
				if m["recompute_pending"] == true {
					pending = fmt.Sprint(m["model_name"])
					continue
				}
				modelID, modelName = fmt.Sprint(m["model_id"]), fmt.Sprint(m["model_name"])
				break
			}
			if modelID == "" && pending != "" {
				notes = append(notes, "First touch model "+pending+" is still being recomputed, so its ROI wasn't used")
			}
		}
	}
	if modelID == "" && needFirstTouch {
		skipped := []string{"closer check skipped: no active First touch model. Add one with " +
			"`p202 attribution model create --model-name \"First touch\" --model-type first_touch` so winners can tell new-buyer sources from closers"}
		if len(notes) > 0 { // a First touch model exists but is still being recomputed
			skipped = append(notes, "closer check skipped until it finishes")
		}
		if !countSales {
			return nil, skipped
		}
		// --payout still needs each row's sales, which the Last touch model counts (every account has one by default):
		// read them without a first-touch model, and the closer check (model "") stays off.
		notes = skipped
	}
	if modelID == "" && len(notes) == 0 {
		notes = append(notes, "no active First touch model, so rows were checked on assists only. Add one with "+
			"`p202 attribution model create --model-name \"First touch\" --model-type first_touch` to check first-touch ROI too")
	}
	q := map[string]string{"group_by": groupBy, "limit": strconv.Itoa(attributionPage)}
	if modelID != "" {
		q["model_id"] = modelID
	}
	// With --payout (countSales) every sale is worth the payout, but the classic report counts a converted click once
	// however many sales it had. Last-touch credit is one per sale on the converting click, so on the classic rows'
	// own clicks it counts their sales: the same request carries it as the compare model.
	salesModel := ""
	if countSales {
		id, name, pending, err := activeModelOfType(c, "last_touch")
		switch {
		case err != nil:
			notes = append(notes, salesNote+": the Last touch model list couldn't be read ("+err.Error()+")")
		case id != "":
			q["compare_model_id"], salesModel = id, name
		case pending != "":
			notes = append(notes, salesNote+": Last touch model "+pending+" is still being recomputed")
		default:
			notes = append(notes, salesNote+": there is no active Last touch model to count sales with. Add one with "+
				"`p202 attribution model create --model-name \"Last touch\" --model-type last_touch`")
		}
	}
	// The same window as the classic report. Without a lower bound the classic report runs from the first click, while
	// the attribution report would default to the last 30 days, so a missing time_from is sent as 0 (all time); a
	// missing time_to defaults to now on both.
	// The classic report counts the clicks made in the range, so a bounded range asks for the click cohort: credits
	// and assists landing on clicks made in the range, whenever they converted. All time is the same in both cohorts,
	// so it reads the default (conversion) cohort, which the rollup serves.
	if params["period"] != "" || bound("time_from") != "" || bound("time_to") != "" {
		q["cohort"] = "click"
	}
	if params["period"] != "" {
		q["period"] = params["period"]
	} else {
		q["time_from"] = "0"
		if bound("time_from") != "" {
			q["time_from"] = bound("time_from")
		}
		if bound("time_to") != "" {
			q["time_to"] = bound("time_to")
		}
	}
	rows, partial, pageNotes, err := fetchCheckRows(c, q, keys)
	if err != nil {
		// A server from before keys and the click cohort (one change brought both) names what it refused; drop it and
		// read again once. Without keys every row is paged through; without the click cohort attribution counts sales
		// converted in the range (credited to clicks of any age), so the populations differ at the range's edges.
		// TEST and CLOSER only hold a row for a closer look, so the check still runs, and says so.
		retry := false
		if len(keys) > 0 && refusesParam(err, "keys") {
			keys, retry = nil, true
		}
		if q["cohort"] != "" && refusesParam(err, "cohort") {
			delete(q, "cohort")
			notes = append(notes, cohortEdgeNote)
			retry = true
		}
		if retry {
			rows, partial, pageNotes, err = fetchCheckRows(c, q, keys)
		}
	}
	if err != nil {
		return nil, append(notes, "attribution check skipped: "+err.Error())
	}
	notes = append(notes, pageNotes...)
	check := &starterCheck{model: modelName, minAssists: minAssists, byKey: map[string]map[string]interface{}{}, partial: partial, salesModel: salesModel}
	for _, r := range rows {
		check.byKey[fmt.Sprint(r["key"])] = r
	}
	return check, notes
}

// maxPayout bounds --payout: a billion per conversion is far past any real order value, and keeps
// conversions × payout finite for any count a report can hold.
const maxPayout = 1e9

// attributionPage is the attribution report's largest page (AttributionReports::MAX_LIMIT), and the most keys one
// request takes.
const attributionPage = 1000

// fetchCheckRows reads the attribution rows for keys, 1000 keys a request: the server computes the whole report for
// every request, so asking for the rows by key reads it once instead of once per page. Without keys it pages through
// every row.
func fetchCheckRows(c *api.Client, q map[string]string, keys []string) ([]map[string]interface{}, bool, []string, error) {
	if len(keys) == 0 {
		return fetchAllAttributionRows(c, q)
	}
	var all []map[string]interface{}
	var notes []string
	partial := false
	for start := 0; start < len(keys); start += attributionPage {
		chunk := keys[start:min(start+attributionPage, len(keys))]
		page := map[string]string{"keys": strings.Join(chunk, ",")}
		for k, v := range q {
			page[k] = v
		}
		rows, p, n, err := fetchAllAttributionRows(c, page)
		if err != nil {
			return nil, false, nil, err
		}
		if start == 0 {
			notes = n // the backfill and cohort notes describe the report, not the chunk
		}
		all = append(all, rows...)
		partial = partial || p
	}
	return all, partial, notes, nil
}

// cohortEdgeNote is printed when a bounded range was read in the conversion cohort (a server without cohort=click).
const cohortEdgeNote = "this server counts attribution by sale date (it predates cohort=click), while the classic rows count " +
	"clicks made in the range, so clicks near the range's edges can differ"

// fetchAllAttributionRows pages through the attribution breakdown (offset, while offset+rows < meta.groups). A server
// from before offset existed refuses it (422); then the rows already read are kept and a note says how many of how
// many were checked. A note also says when the pre-upgrade backfill is still running (meta.backfill not null).
func fetchAllAttributionRows(c *api.Client, q map[string]string) ([]map[string]interface{}, bool, []string, error) {
	var all []map[string]interface{}
	var notes []string
	for offset := 0; ; {
		page := map[string]string{}
		for k, v := range q {
			page[k] = v
		}
		if offset > 0 {
			page["offset"] = strconv.Itoa(offset)
		}
		data, err := c.Get("attribution/reports/breakdown", page)
		if err != nil {
			// Only the server's refusal of offset itself means "no paging here"; any other failure (an expired key, a
			// network error, a server error) leaves the check incomplete, so it is discarded.
			if offset > 0 && refusesOffset(err) {
				notes = append(notes, fmt.Sprintf("checked the top %d attribution rows; this server can't page the attribution report, so rows past them are marked unchecked", len(all)))
				return all, true, notes, nil //nolint:nilerr // a server without offset paging: keep the first page, marked partial
			}
			return nil, false, nil, err
		}
		var resp struct {
			Data []map[string]interface{} `json:"data"`
			Meta struct {
				Groups   *int        `json:"groups"`
				Backfill interface{} `json:"backfill"`
				Cohort   string      `json:"cohort"`
			} `json:"meta"`
		}
		if err := json.Unmarshal(data, &resp); err != nil {
			return nil, false, nil, err
		}
		if offset == 0 && resp.Meta.Backfill != nil {
			notes = append(notes, "attribution is incomplete for this range while older conversions are backfilled")
		}
		// A server that took cohort=click without applying it (none should: unknown parameters are refused).
		if offset == 0 && q["cohort"] != "" && resp.Meta.Cohort != q["cohort"] {
			notes = append(notes, cohortEdgeNote)
		}
		all = append(all, resp.Data...)
		if resp.Meta.Groups == nil {
			if len(resp.Data) == attributionPage {
				notes = append(notes, fmt.Sprintf("checked the top %d attribution rows; this server doesn't say how many there are, so rows past them are marked unchecked", len(all)))
				return all, true, notes, nil
			}
			return all, false, notes, nil
		}
		if len(resp.Data) == 0 || len(all) >= *resp.Meta.Groups {
			return all, false, notes, nil
		}
		offset = len(all)
	}
}

// refusesOffset says whether err is a server refusing the offset parameter (a server from before attribution paging:
// 422 "Unknown parameter(s): offset").
func refusesOffset(err error) bool {
	return refusesParam(err, "offset")
}

// refusesParam reports whether err is the server's 422 refusing the named parameter as unknown (a server that predates
// it), not one refusing its value.
func refusesParam(err error, name string) bool {
	var apiErr *api.APIError
	if !errors.As(err, &apiErr) || apiErr.Status != 422 || !strings.Contains(apiErr.Message, "Unknown parameter") {
		return false
	}
	if _, ok := apiErr.FieldErrors[name]; ok {
		return true
	}
	return strings.Contains(apiErr.Message, name)
}

// applyStarterCheck adds first-touch ROI and assists to a CUT row and moves it to TEST when it starts sales: it pays
// for itself as a first click (first-touch ROI 0% or better), or it had a click in at least --min-assists sales that
// another row closed. Cutting it on last-click numbers would likely lose those sales.
func applyStarterCheck(row map[string]interface{}, check *starterCheck) {
	if check == nil {
		return
	}
	a, ok := check.byKey[fmt.Sprint(row["id"])]
	if !ok {
		if check.partial {
			// Past the rows the server could return: it may start sales, but that couldn't be checked.
			row["attribution_checked"] = false
			row["reason"] = fmt.Sprintf("%s (attribution not checked: past the rows this server can return)", row["reason"])
		}
		return
	}
	assists := int64(toFloat(a["assisted_conversions"]))
	row["assisted_conversions"] = assists
	var why []string
	if roi, ok := check.firstTouchROI(a); check.model != "" && ok { // no ROI when the row had no cost in the attribution range
		row["first_touch_roi"] = roi
		if roi >= 0 {
			why = append(why, fmt.Sprintf("%s ROI %+.1f%%", check.model, roi))
		}
	}
	atLeast, paysInOwn := check.ownCurrencyROI(a)
	if paysInOwn {
		row["first_touch_roi_at_least"] = atLeast
		why = append(why, check.inOwnCurrency(a, atLeast))
	}
	if check.minAssists > 0 && assists >= check.minAssists {
		why = append(why, fmt.Sprintf("%d assists", assists))
	}
	if len(why) > 0 {
		row["bucket"] = "TEST"
		row["reason"] = fmt.Sprintf("%s, but starts sales (%s). Test a cut on part of the traffic before making it",
			row["reason"], strings.Join(why, ", "))
	}
	if !paysInOwn && check.roiInTwoCurrencies(a) {
		check.markUnchecked(row)
	}
}

// overrideModel is a validated --first-touch-model: an active first_touch model, possibly still being recomputed.
type overrideModel struct {
	id, name string
	pending  bool
}

// firstTouchOverride reads --first-touch-model and checks it names an active first_touch model. The ROI is reported as
// first-touch ROI, and an inactive model has no credits, so either mistake would make the check wrong or silent.
func firstTouchOverride(c *api.Client, cmd *cobra.Command) (overrideModel, error) {
	id, _ := cmd.Flags().GetString("first-touch-model")
	if id == "" {
		return overrideModel{}, nil
	}
	data, err := c.Get("attribution/models/"+id, nil)
	if err != nil {
		return overrideModel{}, err
	}
	var resp struct {
		Data map[string]interface{} `json:"data"`
	}
	if err := json.Unmarshal(data, &resp); err != nil {
		return overrideModel{}, err
	}
	if t := fmt.Sprint(resp.Data["model_type"]); t != "first_touch" {
		return overrideModel{}, validationError("--first-touch-model %s is a %s model; the check needs a first_touch model", id, t).
			WithHint("`p202 attribution model list` shows each model's type; omit the flag to use the first active First touch model.")
	}
	if st := fmt.Sprint(resp.Data["status"]); st != "active" {
		return overrideModel{}, validationError("--first-touch-model %s is %s; the check needs an active first_touch model", id, st).
			WithHint("%s", "Activate it with `p202 attribution model update "+id+" --status active`, or omit the flag to use the first active First touch model.")
	}
	return overrideModel{id: id, name: fmt.Sprint(resp.Data["model_name"]), pending: resp.Data["recompute_pending"] == true}, nil
}

// applyCloserCheck adds first-touch ROI and assists to a SCALE row and moves it to CLOSER when it loses money under
// first touch: last-click credits it with sales other rows started, so more budget won't bring more new buyers.
func applyCloserCheck(row map[string]interface{}, check *starterCheck) {
	if check == nil || check.model == "" {
		return
	}
	a, ok := check.byKey[fmt.Sprint(row["id"])]
	if !ok {
		if check.partial {
			row["attribution_checked"] = false
			row["reason"] = fmt.Sprintf("%s (attribution not checked: past the rows this server can return)", row["reason"])
		}
		return
	}
	row["assisted_conversions"] = int64(toFloat(a["assisted_conversions"]))
	roi, ok := check.firstTouchROI(a)
	if !ok {
		if atLeast, paysInOwn := check.ownCurrencyROI(a); paysInOwn {
			row["first_touch_roi_at_least"] = atLeast
			row["reason"] = fmt.Sprintf("%s (%s)", row["reason"], check.inOwnCurrency(a, atLeast))
		} else if check.roiInTwoCurrencies(a) {
			check.markUnchecked(row)
		}
		return
	}
	row["first_touch_roi"] = roi
	if roi < 0 {
		row["bucket"] = "CLOSER"
		row["reason"] = fmt.Sprintf("%s, but loses money under %s (ROI %+.1f%%): it closes sales other rows start, so more budget "+
			"won't bring more new buyers. Check what feeds it before scaling", row["reason"], check.model, roi)
	}
}

// triageCmd builds `report losers` / `report winners`.
func triageCmd(use, short string, wantWinners bool) *cobra.Command {
	c := &cobra.Command{
		Use:   use,
		Short: short,
		RunE: func(cmd *cobra.Command, args []string) error {
			if v, _ := cmd.Flags().GetString("first-touch-model"); v != "" && !positiveIntPattern.MatchString(v) {
				return validationError("invalid --first-touch-model %q: a positive whole number", v).
					WithHint("Run `p202 attribution model list` to find model ids.")
			}
			if cmd.Flags().Lookup("min-assists") != nil {
				if n, _ := cmd.Flags().GetInt64("min-assists"); n < 0 {
					return validationError("--min-assists must be 0 or more; got %d", n).
						WithHint("0 turns the assists rule off; 1 (the default) holds back any row that had a click in a sale another row closed.")
				}
			}
			payoutFlag, _ := cmd.Flags().GetFloat64("payout")
			// An explicit 0 is refused too: every payout branch below needs a positive value, so 0 would silently
			// read as no --payout at all (recorded revenue) rather than as zero revenue per conversion.
			if (cmd.Flags().Changed("payout") && payoutFlag <= 0) || payoutFlag < 0 || math.IsNaN(payoutFlag) || math.IsInf(payoutFlag, 0) {
				return validationError("--payout must be more than 0; got %g", payoutFlag).
					WithHint("Pass your revenue per conversion, like 160 for a $160 average order.")
			}
			// A finite but huge payout times a row's conversions overflows to +Inf, which JSON can't encode.
			if payoutFlag > maxPayout {
				return validationError("--payout must be at most %.0f; got %g", maxPayout, payoutFlag).
					WithHint("Pass your revenue per conversion, like 160 for a $160 average order.")
			}
			minSure := int64(-1)
			if cmd.Flags().Lookup("min-sure") != nil {
				minSure, _ = cmd.Flags().GetInt64("min-sure")
				if minSure < 0 || minSure > 99 {
					return validationError("--min-sure must be 0 to 99; got %d", minSure).
						WithHint("90 (the default) lists the rows the waste model is 90%% sure or more lose money; 0 lists every row with its odds.")
				}
				if mc, _ := cmd.Flags().GetFloat64("max-cpc"); mc > 0 && cmd.Flags().Changed("min-sure") {
					return validationError("--min-sure judges a row's cost per conversion, which --max-cpc (a cost per click) doesn't set").
						WithHint("Drop --max-cpc and pass --payout (your revenue per conversion) to judge rows with odds, or drop --min-sure.")
				}
			}
			campaignID, _ := cmd.Flags().GetString("aff_campaign_id")
			if campaignID != "" && !isAllDigits(campaignID) {
				return campaignIDError(campaignID)
			}
			client, err := api.NewFromConfig()
			if err != nil {
				return err
			}
			minClicks, _ := cmd.Flags().GetFloat64("min-clicks")
			maxCPC, _ := cmd.Flags().GetFloat64("max-cpc")

			params := collectReportParams(cmd)
			breakdown, _ := cmd.Flags().GetString("breakdown")
			if breakdown == "" {
				breakdown = "keyword"
			}
			params["breakdown"] = resolveDimension(breakdown)

			// An explicit --first-touch-model is validated before any report is read, so a bad one is refused even when
			// the check would then be skipped for another reason (a filter, a dimension, a mixed range).
			noCheck, _ := cmd.Flags().GetBool("no-attribution-check")
			var override overrideModel
			if !noCheck {
				if override, err = firstTouchOverride(client, cmd); err != nil {
					return err
				}
			}

			// The break-even CPC target: --max-cpc as given, else payout × each row's conversion rate (in classify).
			// --payout sets the payout without filtering the report; --aff-campaign-id reads its campaign's payout but
			// also filters the report to that campaign, which turns the attribution check off.
			var payout float64
			switch {
			case maxCPC > 0:
			case payoutFlag > 0:
				payout = payoutFlag
			case campaignID != "":
				if payout, err = fetchCampaignPayout(client, campaignID); err != nil {
					return err
				}
			}

			rows, truncated, err := fetchBreakdownRows(client, params, breakdownReadRows)
			if err != nil {
				return err
			}

			// Each listed row, with the raw figures it was classified on. With --payout, winners also keeps the other
			// converting rows (maybe): counted per sale, they may be profitable.
			var picked, maybe []*triageRow
			unknownNet := 0
			for _, r := range rows {
				clicks := toFloat(r["total_clicks"])
				leads := toFloat(r["total_leads"])
				cost := toFloat(r["total_cost"])
				net := toFloat(r["total_net"])
				if payoutFlag > 0 {
					// The stated revenue per conversion values every row's sales, so a row profitable at that payout is
					// a winner (and one that isn't, a loser) whatever the campaign's recorded income says.
					net = leads*payoutFlag - cost
				}
				if clicks < minClicks {
					continue
				}
				// Null: the row earned in two currencies, so it has no profit to be a winner on. Its cost still judges it.
				if v, ok := r["total_net"]; ok && v == nil && r["total_income"] != nil && payoutFlag <= 0 {
					unknownNet++
				}
				t := &triageRow{clicks: clicks, leads: leads, cost: cost}
				bucket, reason := t.classify(net, payout, maxCPC)
				t.row = map[string]interface{}{"name": r["name"], "bucket": bucket, "reason": reason}
				for _, f := range append([]string{"id"}, triageFigures...) {
					if v, ok := r[f]; ok {
						t.row[f] = v
					}
				}
				if payoutFlag > 0 {
					// The command's own figure, under its own name: total_net stays the breakdown's. payout_net is
					// sales × payout − total_cost (sales: total_leads unless counted), to the 5 decimals money is stored at.
					t.row["payout"] = payoutFlag
					t.row["payout_net"] = round(net, 5)
				}
				switch {
				case wantWinners && bucket == "SCALE", !wantWinners && bucket == "CUT":
					picked = append(picked, t)
				case wantWinners && payoutFlag > 0 && leads > 0:
					// Any converting row that isn't SCALE per converted click (a loss, break-even, or CUT by its
					// break-even CPC) may be profitable once each of its sales counts.
					maybe = append(maybe, t)
				}
			}
			// The attribution check reads only the rows kept (and maybe), by id.
			var notes []string
			if unknownNet > 0 {
				notes = append(notes, fmt.Sprintf("%d row(s) earned in more than one currency, so their profit is not known: "+
					"they are judged only on spend with no conversion and on break-even CPC (--payout values each conversion instead)", unknownNet))
			}
			if !noCheck && len(picked)+len(maybe) > 0 {
				var keys []string
				for _, t := range append(append([]*triageRow{}, picked...), maybe...) {
					if id, ok := t.row["id"]; ok && id != nil {
						keys = append(keys, fmt.Sprint(id))
					}
				}
				var check *starterCheck
				var checkNotes []string
				check, checkNotes = loadAttributionCheck(client, cmd, params["breakdown"], params, wantWinners, override, keys, payoutFlag > 0)
				notes = append(notes, checkNotes...)
				if check != nil {
					check.payout = payoutFlag
					if check.salesModel != "" {
						var dropped int
						picked, dropped = check.revalueBySales(picked, maybe, wantWinners, payoutFlag, payout, maxCPC)
						if dropped > 0 {
							notes = append(notes, fmt.Sprintf("%d row(s) CUT on converted clicks cover their break-even once every sale counts "+
								"(several sales on one click, counted by Last touch model %s), so they aren't listed", dropped, check.salesModel))
						}
					}
				}
				for _, t := range picked {
					if wantWinners {
						applyCloserCheck(t.row, check)
					} else {
						applyStarterCheck(t.row, check)
					}
				}
				if check != nil && check.unread > 0 {
					notes = append(notes, fmt.Sprintf("%d row(s) could not be checked on first-touch ROI: part of the revenue credited to them is in "+
						"another currency and nothing converts it (`p202 attribution breakdown --model <id>` lists it; --payout values each conversion instead)", check.unread))
				}
				if payoutFlag > 0 && (check == nil || check.salesModel == "") && !hasPrefix(notes, salesNote) {
					notes = append(notes, salesNote)
				}
			} else if payoutFlag > 0 && len(picked) > 0 {
				notes = append(notes, salesNote)
			}
			// The waste model's odds: losers lists the rows it is --min-sure sure lose money, with how sure.
			if minSure >= 0 && len(picked) > 0 {
				if maxCPC > 0 {
					notes = append(notes, "with --max-cpc the rows are listed without the waste model's odds, which judge a cost per conversion")
				} else {
					want := map[string]bool{}
					for _, t := range picked {
						if k, ok := wasteRowKey(t.row["id"]); ok {
							want[k] = true
						}
					}
					odds, why, err := wasteOdds(client, params, payout, want)
					if err != nil {
						return err
					}
					if why != "" {
						notes = append(notes, why)
					} else {
						var held string
						picked, held = applyWasteOdds(picked, odds, int(minSure))
						if held != "" {
							notes = append(notes, held)
						}
					}
				}
			}
			listed := make([]map[string]interface{}, 0, len(picked))
			for _, t := range picked {
				listed = append(listed, t.row)
			}
			netField := "total_net"
			if payoutFlag > 0 {
				netField = "payout_net"
			}
			sortRowsBy(listed, netField, !wantWinners) // losers: worst first; winners: best first
			// The classic bucket first (CUT / SCALE), then the rows the attribution check held back (TEST / CLOSER).
			first := "CUT"
			if wantWinners {
				first = "SCALE"
			}
			sort.SliceStable(listed, func(i, j int) bool { return listed[i]["bucket"] == first && listed[j]["bucket"] != first })
			// Encoded before the notes, so a failure leaves stderr the error alone.
			out, err := pageJSON(listed, map[string]interface{}{"truncated": truncated})
			if err != nil {
				return withHint(err, "%s", breakdownFiguresHint)
			}
			for _, n := range notes {
				fmt.Fprintln(cmd.ErrOrStderr(), "Note: "+n)
			}
			if truncated {
				noteForPeople(cmd, coversFirstRowsNote(params["breakdown"], "most clicks first"))
			}
			return render(out)
		},
	}
	return c
}

// triageFigures are the breakdown's figures a triage row lists, as the server sent them: they read as `report
// breakdown`'s for the same traffic. Rounding them here made a $0.00375 cost 0 and a $0.00125 CPC 0.0013; the table
// view rounds for display, for every report alike.
var triageFigures = []string{"total_clicks", "total_leads", "total_cost", "total_net", "avg_cpc"}

// triageRow is one classic row being triaged: its output row and the raw figures it is classified on.
type triageRow struct {
	row                 map[string]interface{}
	clicks, leads, cost float64
}

func (t *triageRow) avgCPC() float64 {
	if t.clicks > 0 {
		return t.cost / t.clicks
	}
	return 0
}

// classify buckets the row with leads as its sale count; net is its profit.
func (t *triageRow) classify(net, payout, maxCPC float64) (string, string) {
	return classify(t.clicks, t.leads, t.cost, net, t.avgCPC(), payout, maxCPC)
}

// revalueBySales re-values the rows the check read at --payout per sale: Last-touch credit on a row's clicks counts its
// sales, where the classic report counts each converted click once. A row keeps at least one sale per converted click
// (the worker may not have credited the newest yet). Losers drops the rows that cover their break-even once every sale
// counts (returned as dropped); winners adds the maybe rows that become profitable. Rows the check has no figure for
// keep their converted-click valuation.
func (c *starterCheck) revalueBySales(out, maybe []*triageRow, wantWinners bool, payoutFlag, payout, maxCPC float64) ([]*triageRow, int) {
	kept := make([]*triageRow, 0, len(out)+len(maybe))
	dropped := 0
	for i, t := range append(append([]*triageRow{}, out...), maybe...) {
		listed := i < len(out)
		a, ok := c.byKey[fmt.Sprint(t.row["id"])]
		if !ok || a["compare_attributed_conversions"] == nil {
			if listed {
				kept = append(kept, t)
			}
			continue
		}
		sales := math.Max(toFloat(a["compare_attributed_conversions"]), t.leads)
		net := sales*payoutFlag - t.cost
		bucket, reason := classify(t.clicks, sales, t.cost, net, t.avgCPC(), payout, maxCPC)
		t.row["sales"] = sales
		t.row["payout_net"] = round(net, 5)
		t.row["bucket"], t.row["reason"] = bucket, reason
		switch {
		case wantWinners && bucket == "SCALE", !wantWinners && bucket == "CUT":
			kept = append(kept, t)
		case listed:
			dropped++
		}
	}
	return kept, dropped
}

// hasPrefix reports whether any note starts with prefix.
func hasPrefix(notes []string, prefix string) bool {
	for _, n := range notes {
		if strings.HasPrefix(n, prefix) {
			return true
		}
	}
	return false
}

// classify buckets a row into SCALE / WATCH / CUT with a human reason.
func classify(clicks, leads, cost, net, avgCPC, payout, maxCPC float64) (string, string) {
	target := maxCPC
	if target <= 0 && payout > 0 && clicks > 0 {
		target = payout * (leads / clicks)
	}
	if leads == 0 && cost > 0 {
		return "CUT", "spent $" + reasonDollars(cost) + ", 0 conversions"
	}
	if target > 0 && avgCPC > target {
		return "CUT", "CPC $" + reasonDollars(avgCPC) + " > breakeven $" + reasonDollars(target)
	}
	if net > 0 && leads > 0 {
		return "SCALE", fmt.Sprintf("profit +$%s, %d conv", reasonDollars(net), int64(leads))
	}
	if net < 0 {
		return "WATCH", "loss $" + reasonDollars(net)
	}
	return "WATCH", "break-even"
}

// reasonDollars is an amount in a reason: to the cent, and below a cent as the table shows it, so a $0.00375 spend
// doesn't read "spent $0.00".
func reasonDollars(v float64) string {
	if v == 0 || math.Abs(v) >= 0.01 {
		return fmt.Sprintf("%.2f", v)
	}
	return output.FormatNumber(v)
}

// sortRowsBy sorts rows by a numeric field; asc=true sorts ascending.
func sortRowsBy(rows []map[string]interface{}, field string, asc bool) {
	sort.SliceStable(rows, func(i, j int) bool {
		a, b := toFloat(rows[i][field]), toFloat(rows[j][field])
		if asc {
			return a < b
		}
		return a > b
	})
}

// triageReadNote ends `report losers` and `report winners`' help: what they read.
var triageReadNote = fmt.Sprintf("It reads up to the %d rows with the most clicks; truncated: true says there were more.", breakdownReadRows)

func init() {
	addReportFilters(reportBreakevenCmd)
	reportBreakevenCmd.Flags().StringP("breakdown", "b", "keyword", "Dimension")
	enumFlag(reportBreakevenCmd, "breakdown", rankedDimensionEnum())
	reportBreakevenCmd.Flags().Float64("max-cpc", 0, "Override the payout-derived break-even CPC target")
	reportBreakevenCmd.Flags().StringP("limit", "l", "", "Rows per page (default 50, max 500)")
	reportBreakevenCmd.Flags().StringP("offset", "o", "", "Rows to skip")
	reportCmd.AddCommand(reportBreakevenCmd)

	losers := triageCmd("losers", "Rows to CUT by last click: only zero-conversion spend unless --payout or --max-cpc; rows that start sales come back as TEST", false)
	losers.Long = "Rows to CUT from the classic (last-click) report: zero conversions with spend, or CPC above break-even.\n" +
		"To compare first with last touch, use `p202 attribution breakdown --compare-model first_touch`.\n" +
		"Break-even is --max-cpc, or a payout × the row's own conversions per click: --payout (your revenue per conversion) or\n" +
		"the payout of --aff-campaign-id (a payout that cannot be read fails the command). Without one, only\n" +
		"zero-conversion spend is CUT: a row that sells at a loss is WATCH and isn't listed. --payout doesn't filter the report, so the attribution check below still runs, and it\n" +
		"values every sale the command reports at that payout: payout_net, and the first-touch ROI below. The classic report\n" +
		"counts a converted click once however many sales it had, so the check also reads the Last touch model, whose\n" +
		"credits count each row's sales, and values the rows it reads per sale (a stderr note says when it can't).\n\n" +
		"Each CUT row is then checked against the attribution report for the same dimension and range. A row that\n" +
		"starts sales comes back as TEST, with its first-touch ROI and assists: it pays for itself as a first click\n" +
		"(first-touch ROI 0% or better), or it had a click in at least --min-assists sales (default 1) that another row\n" +
		"closed. Cutting it on last-click numbers would likely lose those sales, so test a cut on part of its traffic first.\n\n" +
		"The check runs for campaign, ppc_account (traffic source account), landing_page, keyword and country. ROI comes from the\n" +
		"first active First touch model (or --first-touch-model); without one, rows are checked on assists only. It needs\n" +
		"an attribution:read key; when it can't run, the command still lists the classic losers and says why on stderr.\n" +
		"A filter other than the breakdown itself (an entity id, --keyword, --show, --ip, ...) turns the check off: the\n" +
		"attribution report is account-wide.\n" +
		"On a server that can't page the attribution report, rows past the first page are marked attribution_checked:\n" +
		"false. So are rows whose credited revenue is not all in one money (dollars and euros, say): nothing converts it,\n" +
		"so the first-touch ROI is not known (--payout judges them) unless the revenue in the account's own money\n" +
		"covers the cost by itself, which the row then says (first_touch_roi_at_least). --no-attribution-check turns it off.\n\n" +
		"total_clicks, total_leads, total_cost, total_net and avg_cpc are the breakdown's, as `report breakdown` shows them;\n" +
		"payout_net (sales × payout − total_cost, with --payout) is the command's own.\n\n" +
		"Each row also says how sure the waste model is that it loses money (sure_over_target, a whole percent to 99, and\n" +
		"in its reason): the chance its true cost per conversion is above break-even, read from `p202 report waste` for the\n" +
		"same window, filters, clicks and payout. A row with a few clicks starts out as the breakdown's typical row and\n" +
		"its own traffic moves it, so it is not called a loser on noise. Rows under --min-sure (default 90) aren't listed;\n" +
		"a stderr note counts them.\n" +
		"--min-sure is applied to each row on its own: every row listed is at least that sure, so at most 100 − --min-sure\n" +
		"percent of the listed rows (10% at the default) are expected to be within break-even, and fewer, since most are\n" +
		"surer. `p202 report waste` chooses its waste rows together instead: the largest set, surest first, expected to\n" +
		"hold at most one in ten within the target, which admits some rows under 90% that this list leaves out.\n" +
		"On a server without the waste report, or a key whose role may not read it, the rows are listed without odds.\n\n" +
		triageReadNote
	winners := triageCmd("winners", "Rows to SCALE: profitable, converting keywords/geos; closers come back as CLOSER", true)
	winners.Long = "Rows to SCALE from the classic (last-click) report: profitable and converting. Profit is the campaign's\n" +
		"recorded income less cost (total_net), or with --payout (your revenue per conversion) sales × payout less cost\n" +
		"(payout_net), the value the first-touch ROI below then uses too. Sales are counted with the Last touch model where\n" +
		"the check can read it (a converted click can have several), so a source profitable only through repeat sales is\n" +
		"listed too. total_clicks, total_leads, total_cost, total_net and avg_cpc are the breakdown's, as `report breakdown`\n" +
		"shows them.\n\n" +
		"Each SCALE row is then checked against the attribution report under a first-touch model, for the same dimension\n" +
		"and range. A row that loses money under first touch comes back as CLOSER, with its first-touch ROI and assists:\n" +
		"last-click credits it with sales other rows started (retargeting, brand search and email often look like this),\n" +
		"so more budget won't bring more new buyers. Check what feeds it before scaling.\n\n" +
		"The check runs for campaign, ppc_account (traffic source account), landing_page, keyword and country, and needs a First\n" +
		"touch model (the first active one, or --first-touch-model) and an attribution:read key. When it can't run, the\n" +
		"classic winners are still listed with the reason on stderr. A filter other than the breakdown itself (an entity\n" +
		"id, --keyword, --show, ...) turns it off; --no-attribution-check does too.\n\n" +
		triageReadNote
	for _, c := range []*cobra.Command{losers, winners} {
		addReportFilters(c)
		c.Flags().StringP("breakdown", "b", "keyword", "Dimension to triage")
		enumFlag(c, "breakdown", rankedDimensionEnum())
		c.Flags().Float64("min-clicks", 1, "Ignore rows with fewer than N clicks (significance floor)")
		c.Flags().Float64("max-cpc", 0, "Break-even CPC target (else payout × each row's conversions per click, from --payout or the campaign)")
		c.Flags().Float64("payout", 0, "Revenue per conversion, e.g. your average order value: each row's break-even CPC is this × its conversions per click, and its profit at this payout (payout_net; total_net stays the breakdown's) and first-touch ROI value each sale at this. Unlike --aff-campaign-id it doesn't filter the report, so the attribution check still runs")
		reportCmd.AddCommand(c)
	}
	addOutputHelp(losers, winners)
	losers.Flags().String("first-touch-model", "", "Attribution model id for the starter check (from `p202 attribution model list`; default: the first active First touch model)")
	losers.Flags().Bool("no-attribution-check", false, "List classic last-click losers only, without the first-touch starter check")
	winners.Flags().String("first-touch-model", "", "Attribution model id for the closer check (from `p202 attribution model list`; default: the first active First touch model)")
	winners.Flags().Bool("no-attribution-check", false, "List classic last-click winners only, without the first-touch closer check")
	losers.Flags().Int64("min-assists", 1, "A CUT row with at least this many assisted sales comes back as TEST (0 turns the assists rule off)")
	losers.Flags().Int64("min-sure", 90, "List only rows at least this % sure to lose money (0 to 99; 0: all)")
}
