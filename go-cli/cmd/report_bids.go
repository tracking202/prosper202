package cmd

import (
	"encoding/json"
	"errors"
	"math"
	"net/http"
	"strconv"
	"strings"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// economicsFields are a campaign's unit economics as the API names them
// (Prosper202\Bids\CampaignEconomics::FIELDS, without platforms), in its
// order. The flags are their kebab-case spellings.
var economicsFields = []string{
	"model", "order_value", "monthly_churn_pct", "repeat_orders_per_year", "horizon_months",
	"gross_margin_pct", "payment_fees_pct", "refund_rate_pct", "fixed_cost_per_customer",
	"conv_rate_pct", "close_rate_pct", "keep_profit_pct",
}

// economicsModels are CampaignEconomics::MODELS.
var economicsModels = []string{"subscription", "orders"}

// economicsHelp says what each figure is, for the flags of both commands.
var economicsHelp = map[string]string{
	"model":                   "How a customer pays: {values}",
	"order_value":             "What one sale brings in: the monthly price of a subscription, or the value of an order",
	"monthly_churn_pct":       "Subscriptions: % of paying customers who cancel each month",
	"repeat_orders_per_year":  "Orders: extra orders a customer places in a year after the first",
	"horizon_months":          "Months of a customer's revenue to count (1 to 60)",
	"gross_margin_pct":        "% of revenue left after the cost of goods or service (100 when there is none)",
	"payment_fees_pct":        "% of revenue paid in card or payment fees",
	"refund_rate_pct":         "% of sales value refunded (a refunded customer buys nothing after)",
	"fixed_cost_per_customer": "One-off cost of each new customer: onboarding, a free gift, a sales call",
	"conv_rate_pct":           "% of clicks that become a lead or sale",
	"close_rate_pct":          "% of those leads that become paying customers (100 when the conversion is the sale)",
	"keep_profit_pct":         "% of each customer's profit to keep; the target bid spends the rest (0 to 95)",
}

func economicsFlag(field string) string { return strings.ReplaceAll(field, "_", "-") }

// readEconomicsFlags checks the figures given on the command line and
// answers them by their API names, as text for a query string. A figure the
// command line leaves out is not in the map.
func readEconomicsFlags(cmd *cobra.Command) (map[string]string, error) {
	out := map[string]string{}
	for _, field := range economicsFields {
		flag := economicsFlag(field)
		if !cmd.Flags().Changed(flag) {
			continue
		}
		if field == "model" {
			out[field] = enumValue(cmd, flag)
			continue
		}
		raw, _ := cmd.Flags().GetString(flag)
		raw = strings.TrimSpace(raw)
		if field == "horizon_months" {
			n, err := strconv.Atoi(raw)
			if err != nil || n < 1 || n > 60 {
				return nil, validationError("--%s must be a whole number of months from 1 to 60, not %q", flag, raw)
			}
			out[field] = strconv.Itoa(n)
			continue
		}
		v, err := strconv.ParseFloat(raw, 64)
		if err != nil || math.IsNaN(v) || math.IsInf(v, 0) || v < 0 {
			return nil, validationError("--%s must be a number of 0 or more, not %q", flag, raw).
				WithHint("Write it without a currency sign or %%: --%s 12.5", flag)
		}
		out[field] = strconv.FormatFloat(v, 'f', -1, 64)
	}
	return out, nil
}

func addEconomicsFlags(cmd *cobra.Command) {
	for _, field := range economicsFields {
		cmd.Flags().String(economicsFlag(field), "", economicsHelp[field])
	}
	enumFlag(cmd, "model", newEnum(economicsModels))
}

// bidsRouteMissing turns the bare 404 of a server without the bid report
// (before 1.9.81) into a next step; a 404 naming the campaign passes as it is.
func bidsRouteMissing(err error, what string) error {
	var apiErr *api.APIError
	if errors.As(err, &apiErr) && apiErr.Status == http.StatusNotFound && apiErr.Message == "Not found" {
		return withHint(err, "This server has no %s: it came in Prosper202 1.9.81. Upgrade it, or use `p202 report breakeven`, which prices a click from the payout alone.", what)
	}
	if errors.As(err, &apiErr) && apiErr.Status == http.StatusNotFound {
		return withHint(err, "`p202 campaign list` shows the internal campaign ids.")
	}
	return err
}

func requireBidsProfile(cmd *cobra.Command, _ []string) error {
	if err := rejectMultiProfile(cmd); err != nil {
		return withHint(err, "Choose a single install with --profile and use that install's campaign ID.")
	}
	return nil
}

// bidsAnswer is what the command reads of GET reports/bids to tell people
// the result; --json shows the answer whole.
type bidsAnswer struct {
	Data struct {
		Currency string                     `json:"currency"`
		Problems []string                   `json:"problems"`
		Inputs   map[string]json.RawMessage `json:"inputs"`
		Result   *struct {
			TargetCPC     json.Number  `json:"target_cpc"`
			MaxCPC        json.Number  `json:"max_cpc"`
			FirstSaleCPC  json.Number  `json:"first_sale_cpc"`
			TargetCPA     json.Number  `json:"target_cpa"`
			MaxCPA        json.Number  `json:"max_cpa"`
			LifetimeValue json.Number  `json:"lifetime_profit"`
			TargetROAS    json.Number  `json:"target_roas"`
			Payback       *json.Number `json:"payback_months_target"`
		} `json:"result"`
		Current *struct {
			CPC     json.Number `json:"cpc"`
			Source  string      `json:"source"`
			Verdict string      `json:"verdict"`
		} `json:"current"`
		Platforms []struct {
			Name      string      `json:"name"`
			TargetCPC json.Number `json:"target_cpc"`
			TargetCPM json.Number `json:"target_cpm"`
			MaxCPC    json.Number `json:"max_cpc"`
			MaxCPM    json.Number `json:"max_cpm"`
		} `json:"platforms"`
		TrafficSources []struct {
			Name      string      `json:"name"`
			AvgCPC    json.Number `json:"avg_cpc"`
			TargetCPC json.Number `json:"target_cpc"`
			Verdict   string      `json:"verdict"`
		} `json:"traffic_sources"`
		Drivers []struct {
			Label  string      `json:"label"`
			Better json.Number `json:"target_cpc_change_if_20pct_better"`
		} `json:"drivers"`
		Assumptions []string `json:"assumptions"`
	} `json:"data"`
}

// bidsRows is the answer as a table people read: one figure a row.
func bidsRows(a bidsAnswer) []map[string]interface{} {
	rows := []map[string]interface{}{}
	add := func(figure string, value interface{}, note string) {
		rows = append(rows, map[string]interface{}{"figure": figure, "value": value, "note": note})
	}
	r := a.Data.Result
	add("Target CPC", r.TargetCPC, "keeps the profit you set aside")
	add("Most to bid per click", r.MaxCPC, "breaks even over the customer's lifetime")
	add("Breaks even on the first sale", r.FirstSaleCPC, "")
	add("Target cost per customer", r.TargetCPA, "")
	add("Most to pay per customer", r.MaxCPA, "breaks even over the customer's lifetime")
	add("Profit per customer", r.LifetimeValue, "over the horizon, before ad cost")
	add("Target ROAS", r.TargetROAS, "revenue ÷ ad spend")
	if r.Payback != nil {
		add("Payback at the target", *r.Payback, "months")
	} else {
		add("Payback at the target", "", "not within 60 months")
	}
	if c := a.Data.Current; c != nil {
		add("Your CPC now", c.CPC, c.Source+": "+strings.ReplaceAll(c.Verdict, "_", " "))
	}
	for _, p := range a.Data.Platforms {
		add("Target CPC on "+p.Name, p.TargetCPC, "CPM "+p.TargetCPM.String())
		add("Most to bid per click on "+p.Name, p.MaxCPC, "CPM "+p.MaxCPM.String())
	}
	for _, s := range a.Data.TrafficSources {
		add("Target CPC on traffic source "+s.Name, s.TargetCPC, "paying "+s.AvgCPC.String()+": "+strings.ReplaceAll(s.Verdict, "_", " "))
	}
	for i, d := range a.Data.Drivers {
		if i == 3 {
			break
		}
		add("Moves the target most: "+d.Label, d.Better, "target CPC change if 20% better")
	}
	return rows
}

var reportBidsCmd = &cobra.Command{
	Use:   "bids",
	Short: "Target CPC, CPA and CPM per platform from a campaign's lifetime value, with payback",
	Long: "Works out what a campaign can pay for a click, a customer and 1,000 views from what a customer is worth over\n" +
		"their lifetime: a subscription with monthly churn, or orders with repeat purchases, over --horizon-months.\n" +
		"Margin, payment fees, refunds, a fixed cost per customer and the close rate come off it, and the target keeps\n" +
		"--keep-profit-pct of each customer's profit; max_cpc keeps none.\n\n" +
		"Each input comes from the first of: a flag here, the campaign's saved economics (`p202 campaign economics`),\n" +
		"the campaign's own figures, its payout for the order value, and a default. inputs says which, and assumptions\n" +
		"names each default that stands in for something only you know. A figure's flag holds for this report only;\n" +
		"`campaign economics set` saves it.\n\n" +
		"The measured figures: the conversion rate is the window's leads per click, weighed with the account's other\n" +
		"campaigns and taken at its 20th percentile, so a few lucky sales do not raise the bid; the order value is the\n" +
		"first sale per lead (a subscription's price, or its average payment), with the share of income refunded as\n" +
		"the refund rate (taken off once); repeat orders come from all the campaign's customers once 20 are tracked;\n" +
		"churn is an exposure hazard over the last 90 days (past-due subscriptions still at risk) taken at its 80th\n" +
		"percentile, so none lost yet is not 0%. Revenue after the first sale is discounted at 10% a year, the\n" +
		"repeat-order rate halves every 12 months, and a refunded customer buys nothing after.\n\n" +
		"current compares the campaign's own average CPC (or --current-cpc) with the target; traffic_sources does the\n" +
		"same for each traffic source at its own conversion rate, weighed with the campaign's; a verdict of\n" +
		"too_few_sales means fewer than 10 sales stand behind the rate. platforms lists a target CPM for each ad\n" +
		"platform saved with its CTR (`campaign economics set --platform`); none are assumed. drivers ranks the inputs\n" +
		"by how far a 20% change moves the target. Requires --aff-campaign-id (the INTERNAL id from `campaign list`)\n" +
		"and a role that sees the campaign's figures.",
	PreRunE: requireBidsProfile,
	RunE: func(cmd *cobra.Command, args []string) error {
		campaignID, _ := cmd.Flags().GetString("aff_campaign_id")
		if campaignID == "" {
			return validationError("--aff-campaign-id is required (the internal id from `campaign list`)")
		}
		if !isAllDigits(campaignID) {
			return campaignIDError(campaignID)
		}
		overrides, err := readEconomicsFlags(cmd)
		if err != nil {
			return err
		}
		params := collectReportParams(cmd)
		for k, v := range overrides {
			params[k] = v
		}
		if cmd.Flags().Changed("current-cpc") {
			raw, _ := cmd.Flags().GetString("current-cpc")
			v, perr := strconv.ParseFloat(strings.TrimSpace(raw), 64)
			if perr != nil || math.IsNaN(v) || math.IsInf(v, 0) || v <= 0 {
				return validationError("--current-cpc must be a number above 0, not %q", raw)
			}
			params["current_cpc"] = strconv.FormatFloat(v, 'f', -1, 64)
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("reports/bids", params)
		if err != nil {
			return bidsRouteMissing(err, "bid report")
		}
		var answer bidsAnswer
		if err := json.Unmarshal(data, &answer); err != nil {
			return &CLIError{Category: "server", ExitCode: ExitServer, Cause: err,
				Message: "the server's answer to GET reports/bids could not be read: " + err.Error(),
				Hint:    "`p202 report bids --json` with the same flags shows what it sent."}
		}
		if len(answer.Data.Problems) > 0 || answer.Data.Result == nil {
			problems := answer.Data.Problems
			if len(problems) == 0 {
				problems = []string{"the server answered no result"}
			}
			return validationError("no target bids for campaign %s: %s", campaignID, strings.Join(problems, " ")).
				WithHint("Give the missing figure with its flag (--order-value, --conv-rate-pct, ...), or save it once with `p202 campaign economics set %s`.", campaignID)
		}
		if jsonOutput || ndjsonOutput || quietOutput {
			return render(data)
		}
		table, err := json.Marshal(map[string]interface{}{"data": bidsRows(answer)})
		if err != nil {
			return err
		}
		if err := render(table); err != nil {
			return err
		}
		noteTableMoney(cmd, data, table)
		for _, a := range answer.Data.Assumptions {
			noteForPeople(cmd, "Assumed: "+a)
		}
		noteForPeople(cmd, "Money is in "+answer.Data.Currency+". `--json` shows every input and where it came from.")
		return nil
	},
}

// campaignEconomicsCmd is `p202 campaign economics`: Setup › Campaigns'
// figures that `report bids` reads.
func newCampaignEconomicsCmd() *cobra.Command {
	econ := &cobra.Command{
		Use:   "economics",
		Short: "A campaign's unit economics (order value, churn or repeat orders, margin, ...) that `report bids` reads",
	}
	get := &cobra.Command{
		Use:     "get <campaign_id>",
		Short:   "Show a campaign's saved economics (null: not given)",
		Args:    cobra.ExactArgs(1),
		PreRunE: requireBidsProfile,
		RunE: func(cmd *cobra.Command, args []string) error {
			if !isAllDigits(args[0]) {
				return campaignIDError(args[0])
			}
			c, err := api.NewFromConfig()
			if err != nil {
				return err
			}
			data, err := c.Get("campaigns/"+args[0]+"/economics", nil)
			if err != nil {
				return bidsRouteMissing(err, "campaign economics")
			}
			return render(data)
		},
	}
	set := &cobra.Command{
		Use:   "set <campaign_id>",
		Short: "Save a campaign's economics; only the flags given change, --clear forgets",
		Long: "Saves the figures given and leaves the others as they are. --clear names figures to forget (comma-separated,\n" +
			"as the flags spell them, or all), so `report bids` measures them again or uses its default.\n" +
			"--platform replaces the ad platforms the target CPM is worked out for, one flag each: \"name,ctr_pct\" or\n" +
			"\"name,ctr_pct,converts_pct\" (converts_pct is how well the platform's clicks convert against the campaign's\n" +
			"average, 100 the same). --clear platforms forgets them: no platform's CTR is assumed.",
		Args:    cobra.ExactArgs(1),
		PreRunE: requireBidsProfile,
		RunE: func(cmd *cobra.Command, args []string) error {
			if !isAllDigits(args[0]) {
				return campaignIDError(args[0])
			}
			body, err := economicsBody(cmd)
			if err != nil {
				return err
			}
			if len(body) == 0 {
				return validationError("nothing to save: give a figure's flag (--order-value 49, --gross-margin-pct 80, ...), --platform or --clear")
			}
			c, err := api.NewFromConfig()
			if err != nil {
				return err
			}
			data, err := c.Patch("campaigns/"+args[0]+"/economics", body)
			if err != nil {
				return bidsRouteMissing(err, "campaign economics")
			}
			return render(data)
		},
	}
	addEconomicsFlags(set)
	set.Flags().StringArray("platform", nil, "An ad platform, as name,ctr_pct[,converts_pct]; repeat for each (replaces the list)")
	set.Flags().String("clear", "", "Figures to forget, comma-separated, as the flags name them (order-value, gross-margin-pct), platforms, or all")
	econ.AddCommand(get, set)
	return econ
}

// economicsBody is the PATCH body: each figure given as a JSON number (the
// model as text), each cleared one as null, and the platforms when given.
func economicsBody(cmd *cobra.Command) (map[string]interface{}, error) {
	given, err := readEconomicsFlags(cmd)
	if err != nil {
		return nil, err
	}
	body := map[string]interface{}{}
	for field, raw := range given {
		if field == "model" {
			body[field] = raw
			continue
		}
		body[field] = json.Number(raw)
	}
	if cmd.Flags().Changed("platform") {
		lines, _ := cmd.Flags().GetStringArray("platform")
		list, err := platformsFromFlags(lines)
		if err != nil {
			return nil, err
		}
		body["platforms"] = list
	}
	clear, _ := cmd.Flags().GetString("clear")
	if strings.TrimSpace(clear) != "" {
		names := map[string]bool{"platforms": true}
		for _, f := range economicsFields {
			names[f] = true
		}
		for _, raw := range strings.Split(clear, ",") {
			name := strings.ReplaceAll(strings.TrimSpace(raw), "-", "_")
			if name == "all" {
				for n := range names {
					if _, set := body[n]; set {
						return nil, validationError("--clear all and --%s together: say which to keep", economicsFlag(n))
					}
					body[n] = nil
				}
				continue
			}
			if !names[name] {
				return nil, validationError("--clear names %q, which is not a figure", strings.TrimSpace(raw)).
					WithHint("Name figures as the flags spell them: %s, platforms, or all.", strings.ReplaceAll(strings.Join(economicsFields, ", "), "_", "-"))
			}
			if _, set := body[name]; set {
				return nil, validationError("--clear %s and --%s together: say whether to save it or forget it", economicsFlag(name), economicsFlag(name))
			}
			body[name] = nil
		}
	}
	return body, nil
}

// platformsFromFlags reads each --platform as name,ctr_pct[,converts_pct].
func platformsFromFlags(lines []string) ([]map[string]interface{}, error) {
	out := []map[string]interface{}{}
	for _, line := range lines {
		parts := strings.Split(line, ",")
		if len(parts) < 2 || len(parts) > 3 || strings.TrimSpace(parts[0]) == "" {
			return nil, validationError("--platform %q must be name,ctr_pct or name,ctr_pct,converts_pct", line).
				WithHint("For example --platform \"Google Search,6\" --platform \"Meta,1.5,80\".")
		}
		p := map[string]interface{}{"name": strings.TrimSpace(parts[0])}
		for i, key := range []string{"ctr_pct", "converts_pct"} {
			if i+1 >= len(parts) {
				break
			}
			raw := strings.TrimSpace(parts[i+1])
			v, err := strconv.ParseFloat(raw, 64)
			if err != nil || math.IsNaN(v) || math.IsInf(v, 0) || v <= 0 {
				return nil, validationError("--platform %q: %s must be a number above 0, not %q", line, key, raw)
			}
			p[key] = json.Number(strconv.FormatFloat(v, 'f', -1, 64))
		}
		out = append(out, p)
	}
	return out, nil
}

func init() {
	addReportFilters(reportBidsCmd)
	addEconomicsFlags(reportBidsCmd)
	reportBidsCmd.Flags().String("current-cpc", "", "The cost per click you pay now (default: the campaign's average CPC in the window)")
	reportCmd.AddCommand(reportBidsCmd)
}
