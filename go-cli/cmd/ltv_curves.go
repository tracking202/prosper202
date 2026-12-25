package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"regexp"
	"strconv"
	"strings"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// ltvCurvesBy are CohortCurvesController::BY: one row per cohort, traffic
// source, traffic source account or campaign. The server refuses any other `by`.
var ltvCurvesBy = []string{"cohort", "ppc_network", "ppc_account", "campaign"}

// ltvCurvesDecimal is the server's reading of a decimal parameter
// (CohortCurvesController::decimal): digits with an optional fraction of at
// most six, no sign, no exponent.
var ltvCurvesDecimal = regexp.MustCompile(`^[0-9]{1,13}(\.[0-9]{1,6})?$`)

// The server's bounds (CohortCurvesController): months of cohorts read, and a
// page of cohort rows or of source rows (a source row fits its own curve).
const (
	ltvCurvesMinMonths       = 2
	ltvCurvesMaxMonths       = 60
	ltvCurvesMaxCohortRows   = 60
	ltvCurvesMaxSourceRows   = 50
	ltvCurvesCohortTableCols = "cohort,customers,few_customers,months_observed,months_maturing,retained_settled,fitted_month_12,months_active_36,%[1]s_12,%[1]s_24,%[1]s_36"
	ltvCurvesSourceTableCols = "id,name,customers,cohorts,few_customers,fitted_month_12,months_active_36,%[1]s_12,%[1]s_24,%[1]s_36"
)

var ltvCurvesCmd = &cobra.Command{
	Use:   "curves",
	Short: "Cohort retention and LTV curves with fitted ranges, by cohort, traffic source, traffic source account or campaign",
	Long: "Customers grouped by the month they first paid: how many were still active each month after, the\n" +
		"retention curve fitted to them and extended to 36 months, and the revenue a starting customer brings\n" +
		"over 12, 24 and 36 months (what each cohort was paid in each month of its age, a younger cohort's months\n" +
		"to come carried forward by the cohorts that reached them). A customer is\n" +
		"active until the later of their last payment and the end of what their subscription covers; the month\n" +
		"in progress is left out, and so are customers refunded in full. Where customers pay every few months,\n" +
		"the last months may still bring payments: retention is counted through window.settled_through and\n" +
		"each cohort's months_maturing says how many of its months are not counted yet. A cohort of fewer than\n" +
		"30 customers is marked few_customers and not projected, and is left out of the trend.\n\n" +
		"--by ppc_network, ppc_account or campaign gives one row per traffic source, traffic source account or\n" +
		"campaign of the customer's first click, each with its own curve; a row with fewer than 30 customers is marked few_customers.\n" +
		"Without --gross-margin-pct the values are revenue (columns revenue_12 to revenue_36); with it they are\n" +
		"gross profit (gross_profit_12 to gross_profit_36). Prosper202 does not know your margin. Each range is\n" +
		"meant to hold the true value 9 times in 10 (total.range_level); in simulations it did 89 to 97% of the\n" +
		"time. The value assumes newer cohorts go on as older ones did: after a change for newer customers it\n" +
		"lags behind, and the range can miss. The table shows expected\n" +
		"values; --json adds the ranges, every month's retention, the all-cohort curve, whether newer cohorts\n" +
		"retain better or worse than older ones (a test at one month, with its p-value), and the spread\n" +
		"between cohorts. Counts and money only: no customer is named.\n" +
		"`p202 ltv cohorts` is revenue by months since first seen; Analyze › Cohort curves in the app shows this.",
	Example: "  p202 ltv curves\n" +
		"  p202 ltv curves --months 36 --gross-margin-pct 80 --discount-rate-pct 10\n" +
		"  p202 ltv curves --by campaign --gross-margin-pct 75 --json",
	RunE: func(cmd *cobra.Command, args []string) error {
		params, err := collectLtvCurvesParams(cmd)
		if err != nil {
			return err
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("reports/cohort-curves", params)
		if err != nil {
			var apiErr *api.APIError
			if errors.As(err, &apiErr) && apiErr.Status == 404 {
				return withHint(err, "GET /reports/cohort-curves is served from Prosper202 1.9.81; upgrade the server. "+
					"`p202 ltv cohorts` gives revenue by acquisition month on older ones.")
			}
			return err
		}
		if jsonOutput || ndjsonOutput || quietOutput {
			if len(strings.TrimSpace(string(data))) == 0 {
				return emptyAnswerError()
			}
			return renderWithColumns(data, nil, nil)
		}
		flat, columns, err := ltvCurvesTable(data)
		if err != nil {
			return withHint(err, "`p202 ltv curves --json` with the same flags shows what the server sent.")
		}
		if err := renderWithColumns(flat, columns, columns); err != nil {
			return err
		}
		noteForPeople(cmd, ltvCurvesNote(data))
		notePagedRows(cmd, data)
		return nil
	},
}

// collectLtvCurvesParams reads every flag as the server will and refuses what
// it would refuse, before any request.
func collectLtvCurvesParams(cmd *cobra.Command) (map[string]string, error) {
	params := map[string]string{}
	by := getStringFlagOrDefault(cmd, "ltv", "by")
	if by != "" {
		if !containsString(ltvCurvesBy, by) {
			return nil, validationError("--by must be one of %s, got %q", strings.Join(ltvCurvesBy, ", "), by).
				WithHint("cohort (the default) gives one row per month of first payment; ppc_network one per traffic source, ppc_account one per traffic source account, campaign one per campaign.")
		}
		params["by"] = by
	}
	if v := getStringFlagOrDefault(cmd, "ltv", "months"); v != "" {
		n, err := strconv.Atoi(v)
		if err != nil || n < ltvCurvesMinMonths || n > ltvCurvesMaxMonths {
			return nil, validationError("--months must be a whole number from %d to %d, got %q", ltvCurvesMinMonths, ltvCurvesMaxMonths, v).
				WithHint("The months of cohorts read, ending with last month; 24 when left out.")
		}
		params["months"] = strconv.Itoa(n)
	}
	decimals := []struct {
		flag, param, value string
		min, max           float64
		minIncluded        bool
		example            string
	}{
		{"--gross-margin-pct", "gross_margin_pct", getStringFlagOrDefault(cmd, "ltv", "gross_margin_pct"), 0, 100, false, "--gross-margin-pct 80"},
		{"--discount-rate-pct", "discount_rate_pct", getStringFlagOrDefault(cmd, "ltv", "discount_rate_pct"), 0, 50, true, "--discount-rate-pct 10"},
	}
	for _, d := range decimals {
		if d.value == "" {
			continue
		}
		n, perr := strconv.ParseFloat(d.value, 64)
		if !ltvCurvesDecimal.MatchString(d.value) || perr != nil || n > d.max || n < d.min || (!d.minIncluded && n == d.min) {
			lower := fmt.Sprintf("at least %g", d.min)
			if !d.minIncluded {
				lower = fmt.Sprintf("above %g", d.min)
			}
			return nil, validationError("%s must be a plain number %s and at most %g, got %q", d.flag, lower, d.max, d.value).
				WithHint("For example %s (digits, an optional fraction, no %% sign).", d.example)
		}
		params[d.param] = d.value
	}
	maxRows := ltvCurvesMaxCohortRows
	if by != "" && by != "cohort" {
		maxRows = ltvCurvesMaxSourceRows
	}
	if v := getStringFlagOrDefault(cmd, "ltv", "limit"); v != "" {
		n, err := strconv.Atoi(v)
		if err != nil || n < 1 || n > maxRows {
			return nil, validationError("--limit must be a whole number from 1 to %d here, got %q", maxRows, v).
				WithHint("A page holds at most %d cohort rows or %d source rows; page with --offset.", ltvCurvesMaxCohortRows, ltvCurvesMaxSourceRows)
		}
		params["limit"] = strconv.Itoa(n)
	}
	if v := getStringFlagOrDefault(cmd, "ltv", "offset"); v != "" {
		n, err := strconv.Atoi(v)
		if err != nil || n < 0 {
			return nil, validationError("--offset must be a whole number of rows to skip (0 or more), got %q", v).
				WithHint("For example --offset 10.")
		}
		params["offset"] = strconv.Itoa(n)
	}
	return params, nil
}

// ltvCurvesRange is one horizon's value: months active or money.
type ltvCurvesRange struct {
	Months   int          `json:"months"`
	Expected *json.Number `json:"expected"`
}

type ltvCurvesPoint struct {
	Month     int          `json:"month"`
	Retention *json.Number `json:"retention"`
}

// ltvCurvesTable flattens a page of rows into one line each, the expected
// values at the horizons the table shows, and names the columns for its `by`.
// The ranges stay in --json.
func ltvCurvesTable(data []byte) ([]byte, []string, error) {
	var resp struct {
		By        string `json:"by"`
		Truncated *bool  `json:"truncated"`
		Settings  struct {
			ValueBasis string `json:"value_basis"`
		} `json:"settings"`
		Data []struct {
			ID                 *json.Number     `json:"id"`
			Name               *string          `json:"name"`
			Cohort             string           `json:"cohort"`
			Customers          json.Number      `json:"customers"`
			Cohorts            *json.Number     `json:"cohorts"`
			MonthsObserved     *json.Number     `json:"months_observed"`
			MonthsMaturing     *json.Number     `json:"months_maturing"`
			Retention          []json.Number    `json:"retention"`
			FewCustomers       *bool            `json:"few_customers"`
			ProjectedRetention []ltvCurvesPoint `json:"projected_retention"`
			MonthsActive       []ltvCurvesRange `json:"months_active"`
			Ltv                []ltvCurvesRange `json:"ltv"`
		} `json:"data"`
	}
	if err := json.Unmarshal(data, &resp); err != nil {
		return nil, nil, fmt.Errorf("reading the cohort curves answer: %w", err)
	}
	at := func(values []ltvCurvesRange, months int) interface{} {
		for _, v := range values {
			if v.Months == months && v.Expected != nil {
				return *v.Expected
			}
		}
		return nil
	}
	value := ltvCurvesValueColumn(resp.Settings.ValueBasis)
	rows := make([]map[string]interface{}, 0, len(resp.Data))
	for _, r := range resp.Data {
		row := map[string]interface{}{
			"customers":        r.Customers,
			"months_active_36": at(r.MonthsActive, 36),
			value + "_12":      at(r.Ltv, 12),
			value + "_24":      at(r.Ltv, 24),
			value + "_36":      at(r.Ltv, 36),
			"fitted_month_12":  nil,
		}
		for _, p := range r.ProjectedRetention {
			if p.Month == 12 && p.Retention != nil {
				row["fitted_month_12"] = *p.Retention
			}
		}
		if resp.By == "" || resp.By == "cohort" {
			row["cohort"] = r.Cohort
			row["few_customers"] = r.FewCustomers
			row["months_observed"] = r.MonthsObserved
			row["months_maturing"] = r.MonthsMaturing
			row["retained_settled"] = nil
			if n := len(r.Retention); n > 0 {
				row["retained_settled"] = r.Retention[n-1]
			}
		} else {
			row["id"] = r.ID
			row["name"] = r.Name
			row["cohorts"] = r.Cohorts
			row["few_customers"] = r.FewCustomers
		}
		rows = append(rows, row)
	}
	out, err := json.Marshal(map[string]interface{}{"data": rows, "truncated": resp.Truncated})
	if err != nil {
		return nil, nil, fmt.Errorf("encoding the cohort curves table: %w", err)
	}
	columns := ltvCurvesCohortTableCols
	if resp.By != "" && resp.By != "cohort" {
		columns = ltvCurvesSourceTableCols
	}
	return out, strings.Split(fmt.Sprintf(columns, value), ","), nil
}

// ltvCurvesValueColumn names the money columns by what the server priced
// them as: revenue unless a gross margin was given. An answer that does not
// say (a server from before value_basis) keeps the old name.
func ltvCurvesValueColumn(basis string) string {
	switch basis {
	case "revenue":
		return "revenue"
	case "gross_profit":
		return "gross_profit"
	}
	return "ltv"
}

// ltvCurvesNote is the line under the table: the account's all-cohort
// figures, the trend between older and newer cohorts, and what could not be
// measured. "" when the answer has none of them.
func ltvCurvesNote(data []byte) string {
	var resp struct {
		Currency string `json:"currency"`
		Window   struct {
			SettledThrough string `json:"settled_through"`
			MaturingMonths int    `json:"maturing_months"`
		} `json:"window"`
		Settings struct {
			ValueBasis string `json:"value_basis"`
		} `json:"settings"`
		Total struct {
			RefundedCustomers int              `json:"refunded_customers"`
			Customers         int              `json:"customers"`
			Cohorts           int              `json:"cohorts"`
			Problems          []string         `json:"problems"`
			MonthsActive      []ltvCurvesRange `json:"months_active"`
			Ltv               []struct {
				Months   int          `json:"months"`
				Expected *json.Number `json:"expected"`
				Low      *json.Number `json:"low"`
				High     *json.Number `json:"high"`
			} `json:"ltv"`
			Trend *struct {
				Direction string       `json:"direction"`
				Month     int          `json:"month"`
				PValue    *json.Number `json:"p_value"`
			} `json:"trend"`
		} `json:"total"`
	}
	if json.Unmarshal(data, &resp) != nil {
		return ""
	}
	var parts []string
	if resp.Total.Cohorts > 0 {
		line := fmt.Sprintf("All cohorts: %d customers in %d cohorts", resp.Total.Customers, resp.Total.Cohorts)
		name := "36-month LTV"
		switch resp.Settings.ValueBasis {
		case "revenue":
			name = "36-month revenue per customer"
		case "gross_profit":
			name = "36-month gross profit per customer"
		}
		for _, v := range resp.Total.Ltv {
			if v.Months == 36 && v.Expected != nil {
				line += fmt.Sprintf("; %s %s %s", name, v.Expected.String(), resp.Currency)
				if v.Low != nil && v.High != nil {
					line += fmt.Sprintf(" (likely %s to %s)", v.Low.String(), v.High.String())
				}
			}
		}
		if len(resp.Total.Ltv) == 0 {
			if m := resp.Total.MonthsActive; len(m) > 0 && m[len(m)-1].Expected != nil {
				line += fmt.Sprintf("; %s months active over %d", m[len(m)-1].Expected.String(), m[len(m)-1].Months)
			}
		}
		parts = append(parts, line+".")
		if resp.Settings.ValueBasis == "revenue" && len(resp.Total.Ltv) > 0 {
			parts = append(parts, "This is revenue, not profit: --gross-margin-pct gives gross profit.")
		}
		if m := resp.Window.MaturingMonths; m > 0 {
			parts = append(parts, fmt.Sprintf("Customers here can go %d months between payments, so retention is counted through %s.",
				m+1, resp.Window.SettledThrough))
		}
		if n := resp.Total.RefundedCustomers; n > 0 {
			parts = append(parts, fmt.Sprintf("%d customers refunded in full are left out.", n))
		}
	}
	if t := resp.Total.Trend; t != nil {
		p := ""
		if t.PValue != nil {
			p = fmt.Sprintf(" (p = %s)", t.PValue.String())
		}
		switch t.Direction {
		case "better", "worse":
			parts = append(parts, fmt.Sprintf("Newer cohorts retain %s than older ones at month %d%s.", t.Direction, t.Month, p))
		case "flat":
			parts = append(parts, fmt.Sprintf("No clear change between newer and older cohorts at month %d%s.", t.Month, p))
		}
	}
	parts = append(parts, resp.Total.Problems...)
	return strings.Join(parts, " ")
}

func init() {
	ltvCurvesCmd.Flags().StringP("by", "b", "", "Rows per cohort (default), traffic source (ppc_network), traffic source account (ppc_account) or campaign")
	enumFlag(ltvCurvesCmd, "by", newEnum(ltvCurvesBy))
	ltvCurvesCmd.Flags().String("months", "", "Months of cohorts to read, ending with last month (2-60, default 24)")
	ltvCurvesCmd.Flags().String("gross_margin_pct", "", "Your gross margin as a percent of revenue, above 0, up to 100 (left out: values are revenue, not profit)")
	ltvCurvesCmd.Flags().String("discount_rate_pct", "", "A yearly rate future revenue is discounted at, as a percent (0-50, default 0)")
	ltvCurvesCmd.Flags().StringP("limit", "l", "", "Rows per page (cohorts up to 60, sources up to 50)")
	ltvCurvesCmd.Flags().StringP("offset", "o", "", "Pagination offset")
	ltvCmd.AddCommand(ltvCurvesCmd)
}
