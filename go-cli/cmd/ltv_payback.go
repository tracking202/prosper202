package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"regexp"
	"sort"
	"strconv"
	"strings"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// ltvPaybackSources are PaybackMeasures::SOURCES, the dimensions GET
// /reports/payback groups by; the server refuses any other naming `by`.
var ltvPaybackSources = []string{"ppc_network", "ppc_account", "campaign"}

// ltvPaybackDecimal is the server's reading of a decimal parameter
// (PaybackController::decimal): digits with an optional fraction of at most
// six, no sign, no exponent.
var ltvPaybackDecimal = regexp.MustCompile(`^[0-9]{1,13}(\.[0-9]{1,6})?$`)

// ltvPaybackTableColumns are the table's columns; --json, --ndjson and
// --csv keep the whole answer.
var ltvPaybackTableColumns = []string{"id", "name", "spend", "new_customers", "cac", "payback_months",
	"cash_payback_months", "ltv", "ltv_cac", "payback_mark", "ltv_cac_mark"}

var ltvPaybackCmd = &cobra.Command{
	Use:   "payback",
	Short: "Payback months and LTV:CAC per traffic source, from your spend and your customers' revenue, churn and expansion",
	Long: "How many months each traffic source takes to pay back what a new customer cost, and lifetime value\n" +
		"against that cost (LTV:CAC). The cost is the reports' spend in the window over the customers first seen\n" +
		"in it whose first click was through the source; revenue per account, churn, expansion and the share\n" +
		"billed yearly are the source's customers' as they stand. A source with fewer than 20 paying customers\n" +
		"is judged on the account's rates with its own cost (measured.basis is account).\n\n" +
		"Prosper202 does not know your gross margin, so --gross-margin-pct is required. Marks: payback ok\n" +
		"at 12 months or less, warn to 24; LTV:CAC ok at 3 or more, warn from 1. --json adds each source's\n" +
		"levers (what cutting cost, raising revenue per account, cutting churn and the rest would do), the\n" +
		"account's total with its paid and blended figures, and a cumulative curve. Analyze › Payback in\n" +
		"the app shows the same.",
	Example: "  p202 ltv payback --gross-margin-pct 80\n" +
		"  p202 ltv payback --gross-margin-pct 75 --by campaign --period last30 --json\n" +
		"  p202 ltv payback --gross-margin-pct 80 --other-spend 12000 --annual-discount-pct 15",
	RunE: func(cmd *cobra.Command, args []string) error {
		params, err := collectLtvPaybackParams(cmd)
		if err != nil {
			return err
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("reports/payback", params)
		if err != nil {
			var apiErr *api.APIError
			if errors.As(err, &apiErr) && apiErr.Status == 404 {
				return withHint(err, "GET /reports/payback is served from Prosper202 1.9.81; upgrade the server. "+
					"`p202 ltv breakdown --by ppc_account` and `p202 ltv mrr` give its inputs on older ones.")
			}
			return err
		}
		renderWithColumns(data, ltvPaybackTableColumns, nil)
		noteForPeople(cmd, ltvPaybackNote(data))
		notePagedRows(cmd, data)
		return nil
	},
}

// collectLtvPaybackParams reads every flag as the server will and refuses
// what it would refuse, before any request: a dimension it does not group
// by, a gross margin missing or out of range, a number it would not read,
// and a window named twice.
func collectLtvPaybackParams(cmd *cobra.Command) (map[string]string, error) {
	params, err := collectLtvParams(cmd)
	if err != nil {
		return nil, err
	}
	if params["period"] != "" && (params["time_from"] != "" || params["time_to"] != "") {
		return nil, validationError("--period and --time-from/--time-to both name the window").
			WithHint("Give one: the spend and the new customers are counted over the same window.")
	}
	if v := getStringFlagOrDefault(cmd, "ltv", "by"); v != "" {
		if !containsString(ltvPaybackSources, v) {
			return nil, validationError("--by must be one of %s, got %q", strings.Join(ltvPaybackSources, ", "), v)
		}
		params["by"] = v
	}
	margin := getStringFlagOrDefault(cmd, "ltv", "gross_margin_pct")
	if margin == "" {
		return nil, validationError("--gross-margin-pct is required: your gross margin as a percent of revenue").
			WithHint("For example --gross-margin-pct 80. Prosper202 knows your revenue, not what it costs you to deliver it.")
	}
	decimals := []struct {
		flag, param, value string
		min, max           float64
		minIncluded        bool
		example            string
	}{
		{"--gross-margin-pct", "gross_margin_pct", margin, 0, 100, false, "--gross-margin-pct 80"},
		{"--other-spend", "other_spend", getStringFlagOrDefault(cmd, "ltv", "other_spend"), 0, 1e12, true, "--other-spend 12000"},
		{"--annual-discount-pct", "annual_discount_pct", getStringFlagOrDefault(cmd, "ltv", "annual_discount_pct"), 0, 90, true, "--annual-discount-pct 15"},
	}
	for _, d := range decimals {
		if d.value == "" {
			continue
		}
		n, perr := strconv.ParseFloat(d.value, 64)
		if !ltvPaybackDecimal.MatchString(d.value) || perr != nil || n > d.max || n < d.min || (!d.minIncluded && n == d.min) {
			lower := fmt.Sprintf("at least %g", d.min)
			if !d.minIncluded {
				lower = fmt.Sprintf("above %g", d.min)
			}
			return nil, validationError("%s must be a plain number %s and at most %s, got %q", d.flag, lower,
				strconv.FormatFloat(d.max, 'f', -1, 64), d.value).WithHint("For example %s (digits, an optional fraction, no %% sign).", d.example)
		}
		params[d.param] = d.value
	}
	if v := getStringFlagOrDefault(cmd, "ltv", "horizon_months"); v != "" {
		n, err := strconv.Atoi(v)
		if err != nil || n < 12 || n > 240 {
			return nil, validationError("--horizon-months must be a whole number from 12 to 240, got %q", v).
				WithHint("The months of gross profit lifetime value counts; 60 when left out.")
		}
		params["horizon_months"] = strconv.Itoa(n)
	}
	return params, nil
}

// ltvPaybackNote is the line under the table: the account's own figure and
// how many sources borrowed its rates. "" when the answer has neither.
func ltvPaybackNote(data []byte) string {
	var resp struct {
		Data []struct {
			Measured struct {
				Basis string `json:"basis"`
			} `json:"measured"`
		} `json:"data"`
		Total struct {
			Main     *string                    `json:"main"`
			Paid     map[string]json.RawMessage `json:"paid"`
			Blended  map[string]json.RawMessage `json:"blended"`
			Problems map[string]string          `json:"problems"`
		} `json:"total"`
	}
	if json.Unmarshal(data, &resp) != nil {
		return ""
	}
	var parts []string
	switch {
	case len(resp.Total.Problems) > 0:
		keys := make([]string, 0, len(resp.Total.Problems))
		for k := range resp.Total.Problems {
			keys = append(keys, k)
		}
		sort.Strings(keys)
		parts = append(parts, "Account: not judged ("+strings.Join(keys, ", ")+": see --json total.problems).")
	case resp.Total.Main != nil:
		view := resp.Total.Paid
		if *resp.Total.Main == "blended" {
			view = resp.Total.Blended
		}
		payback := "never within 600 months"
		if raw, ok := view["payback_months"]; ok && string(raw) != "null" {
			var months float64
			if json.Unmarshal(raw, &months) == nil {
				payback = fmt.Sprintf("%.1f months", months)
			}
		}
		var ratio float64
		if raw, ok := view["ltv_cac"]; ok && json.Unmarshal(raw, &ratio) == nil {
			parts = append(parts, fmt.Sprintf("Account (%s): payback %s, LTV:CAC %.1f.", *resp.Total.Main, payback, ratio))
		}
	}
	borrowed := 0
	for _, row := range resp.Data {
		if row.Measured.Basis == "account" {
			borrowed++
		}
	}
	if borrowed > 0 {
		parts = append(parts, fmt.Sprintf("%d source(s) listed have fewer than 20 paying customers and use the account's revenue, churn and expansion.", borrowed))
	}
	return strings.Join(parts, " ")
}

func init() {
	addLtvTimeFilters(ltvPaybackCmd)
	ltvPaybackCmd.Flags().StringP("by", "b", "", "Source dimension (default ppc_network)")
	enumFlag(ltvPaybackCmd, "by", newEnum(ltvPaybackSources))
	ltvPaybackCmd.Flags().String("gross_margin_pct", "", "Your gross margin as a percent of revenue, above 0, up to 100 (required)")
	ltvPaybackCmd.Flags().String("other_spend", "", "Spend in the window no click carries (salaries, tools), for the account's blended figure")
	ltvPaybackCmd.Flags().String("annual_discount_pct", "", "The discount annual plans get, as a percent (0-90); moves cash payback")
	ltvPaybackCmd.Flags().String("horizon_months", "", "Months of gross profit lifetime value counts (12-240, default 60)")
	ltvPaybackCmd.Flags().StringP("limit", "l", "", "Rows per page (max 500)")
	ltvPaybackCmd.Flags().StringP("offset", "o", "", "Pagination offset")
	ltvCmd.AddCommand(ltvPaybackCmd)
}
