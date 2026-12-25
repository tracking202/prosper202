package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"math"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"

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
var ltvPaybackTableColumns = []string{"id", "name", "verdict", "spend", "new_customers", "new_on_trial", "cac",
	"payback_months", "payback_low", "payback_high", "ltv_cac", "ltv_cac_low", "ltv_cac_high", "confidence"}

var ltvPaybackCmd = &cobra.Command{
	Use:   "payback",
	Short: "Payback months and LTV:CAC per traffic source, traffic source account or campaign",
	Long: "How many months each source (a traffic source by default; --by names another) takes to pay back what a new paying customer cost, its lifetime\n" +
		"value against that cost (LTV:CAC), each with its likely range (80%), and a verdict: scale, keep, unsure\n" +
		"(its likely range spans both a gain and a loss; customers_to_settle says how many more would settle it)\n" +
		"or cut. The cost is the reports' spend in the window over the new paying customers whose first click was\n" +
		"through the source; customers on a trial widen the range rather than count as paying. Revenue per\n" +
		"account (after refunds), churn and expansion are the source's own, blended with the account's while the\n" +
		"source has little history (measured.basis: source, blended or account).\n\n" +
		"Prosper202 does not know your gross margin: --gross-margin-pct gives it, and when left out the margin\n" +
		"saved on Analyze › Payback is used. --json adds each source's levers, the account's total and a summary\n" +
		"of the verdicts with the spend each holds. Analyze › Payback in the app shows the same.\n\n" +
		"Once the account's model is fitted (daily, or `p202 ltv payback refit`), each source's figures are its\n" +
		"forecasts and the measured ones stay under learning.baseline. Each row's learning block also gives\n" +
		"cac_ceiling, the most a new customer can cost and still pay back within --payback-window-months and\n" +
		"reach --target-ltv-cac at the cautious end of the range, and predicted_value, what a new customer is\n" +
		"predicted to bring in (shown only; nothing is sent). The answer's learning block says which churn model\n" +
		"was chosen and why, each source's credibility weight, the backtest track record and the corrections.",
	Example: "  p202 ltv payback\n" +
		"  p202 ltv payback --gross-margin-pct 75 --by campaign --period last30 --json\n" +
		"  p202 ltv payback --other-spend 12000 --horizon-months 36\n" +
		"  p202 ltv payback --payback-window-months 6 --target-ltv-cac 4 --json",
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
			if errors.As(err, &apiErr) && apiErr.Status == 422 && params["gross_margin_pct"] == "" &&
				strings.HasPrefix(apiErr.FieldErrors["gross_margin_pct"], "Required") {
				return withHint(err, "Pass your margin, for example --gross-margin-pct 80, or save it once on "+
					"Analyze › Payback in the app and leave the flag out from then on.")
			}
			return err
		}
		if err := renderWithColumns(data, ltvPaybackTableColumns, nil); err != nil {
			return err
		}
		noteForPeople(cmd, ltvPaybackNote(data))
		notePagedRows(cmd, data)
		return nil
	},
}

// collectLtvPaybackParams reads every flag as the server will and refuses
// what it would refuse, before any request: a dimension it does not group
// by, a gross margin out of range, a number it would not read, and a window
// named twice. A margin left out is the saved one, which only the server
// knows, so its absence is the server's to refuse.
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
	decimals := []struct {
		flag, param, value string
		min, max           float64
		minIncluded        bool
		example            string
	}{
		{"--gross-margin-pct", "gross_margin_pct", getStringFlagOrDefault(cmd, "ltv", "gross_margin_pct"), 0, 100, false, "--gross-margin-pct 80"},
		{"--other-spend", "other_spend", getStringFlagOrDefault(cmd, "ltv", "other_spend"), 0, 1e12, true, "--other-spend 12000"},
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
	if v := getStringFlagOrDefault(cmd, "ltv", "target_ltv_cac"); v != "" {
		n, perr := strconv.ParseFloat(v, 64)
		if !ltvPaybackDecimal.MatchString(v) || perr != nil || n <= 0 || n > 100 {
			return nil, validationError("--target-ltv-cac must be a plain number above 0 and at most 100, got %q", v).
				WithHint("The LTV:CAC a source has to reach for its cost ceiling, for example --target-ltv-cac 3 (the default).")
		}
		params["target_ltv_cac"] = v
	}
	if v := getStringFlagOrDefault(cmd, "ltv", "payback_window_months"); v != "" {
		n, err := strconv.Atoi(v)
		if err != nil || n < 1 || n > 60 {
			return nil, validationError("--payback-window-months must be a whole number from 1 to 60, got %q", v).
				WithHint("The months a new customer has to pay back its cost, for the cost ceiling; 12 when left out.")
		}
		params["payback_window_months"] = strconv.Itoa(n)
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

// ltvPaybackNote is the line under the table: the account's own figure, the
// verdicts counted with the spend each holds, how many sources lean on the
// account's rates, and the margin when it was the saved one. "" when the
// answer has none of these.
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
		Summary struct {
			Verdicts       map[string]int     `json:"verdicts"`
			SpendByVerdict map[string]float64 `json:"spend_by_verdict"`
		} `json:"summary"`
		Settings struct {
			GrossMarginPct    *float64 `json:"gross_margin_pct"`
			GrossMarginSource string   `json:"gross_margin_source"`
		} `json:"settings"`
		Learning *struct {
			Status   string  `json:"status"`
			Reason   *string `json:"reason"`
			Backtest *struct {
				TrackRecord string `json:"track_record"`
			} `json:"backtest"`
			LastFailure *struct {
				Message       string `json:"message"`
				NextAttemptAt int64  `json:"next_attempt_at"`
			} `json:"last_failure"`
			SharedBenchmark *struct {
				State    string `json:"state"`
				Sentence string `json:"sentence"`
			} `json:"shared_benchmark"`
			Counts *struct {
				SampledShare *float64 `json:"sampled_share"`
			} `json:"counts"`
		} `json:"learning"`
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
	var verdicts []string
	for _, v := range []struct{ key, label string }{
		{"scale", "scale"}, {"keep", "keep"}, {"unsure", "too early"}, {"cut", "cut back"}, {"not_judged", "not judged"},
	} {
		if n := resp.Summary.Verdicts[v.key]; n > 0 {
			verdicts = append(verdicts, fmt.Sprintf("%d %s (spend %s)", n, v.label,
				strconv.FormatFloat(resp.Summary.SpendByVerdict[v.key], 'f', 2, 64)))
		}
	}
	if len(verdicts) > 0 {
		parts = append(parts, "Verdicts: "+strings.Join(verdicts, ", ")+".")
	}
	blended, borrowed := 0, 0
	for _, row := range resp.Data {
		switch row.Measured.Basis {
		case "blended":
			blended++
		case "account":
			borrowed++
		}
	}
	if blended+borrowed > 0 {
		parts = append(parts, fmt.Sprintf("%d source(s) have too little history for rates of their own: %d blended "+
			"with the account's, %d on the account's alone.", blended+borrowed, blended, borrowed))
	}
	if l := resp.Learning; l != nil {
		switch l.Status {
		case "fitted", "stale":
			line := "Figures are the fitted model's forecasts (the measured ones are under learning.baseline)."
			if l.Status == "stale" && l.Reason != nil {
				line += " " + *l.Reason
			}
			if l.Backtest != nil && l.Backtest.TrackRecord != "" {
				line += " Track record: " + l.Backtest.TrackRecord
			}
			if l.SharedBenchmark != nil && l.SharedBenchmark.Sentence != "" {
				line += " " + l.SharedBenchmark.Sentence
			}
			if l.Counts != nil && l.Counts.SampledShare != nil && *l.Counts.SampledShare < 1 {
				line += fmt.Sprintf(" The book is large, so the model was fitted on %d%% of its customers (the same ones every fit);"+
					" figures can differ from a fit on every customer (learning.counts.sampled_share).",
					max(1, int(math.Round(*l.Counts.SampledShare*100))))
			}
			parts = append(parts, line)
		case "none":
			parts = append(parts, "Figures are the measured ones: no model is fitted yet (`p202 ltv payback refit` fits one).")
		default:
			if l.Reason != nil {
				parts = append(parts, "Figures are the measured ones: "+*l.Reason)
			}
		}
		if f := l.LastFailure; f != nil && f.Message != "" {
			parts = append(parts, fmt.Sprintf("%s The maintenance tries again from %s UTC.", f.Message,
				time.Unix(f.NextAttemptAt, 0).UTC().Format("2006-01-02 15:04")))
		}
	}
	if resp.Settings.GrossMarginSource == "saved" && resp.Settings.GrossMarginPct != nil {
		parts = append(parts, fmt.Sprintf("Gross margin %s%%, the one saved on Analyze › Payback.",
			strconv.FormatFloat(*resp.Settings.GrossMarginPct, 'f', -1, 64)))
	}
	return strings.Join(parts, " ")
}

func init() {
	addLtvTimeFilters(ltvPaybackCmd)
	ltvPaybackCmd.Flags().StringP("by", "b", "", "What a row is: ppc_network, a traffic source (default); ppc_account, a traffic source account; or campaign")
	enumFlag(ltvPaybackCmd, "by", newEnum(ltvPaybackSources))
	ltvPaybackCmd.Flags().String("gross_margin_pct", "", "Your gross margin as a percent of revenue, above 0, up to 100 (default: the one saved on Analyze › Payback)")
	ltvPaybackCmd.Flags().String("other_spend", "", "Spend in the window no click carries (salaries, tools), for the account's blended figure")
	ltvPaybackCmd.Flags().String("horizon_months", "", "Months of gross profit lifetime value counts (12-240, default 60)")
	ltvPaybackCmd.Flags().String("payback_window_months", "", "Months to pay back a customer's cost, for the cost ceiling (1-60, default 12)")
	ltvPaybackCmd.Flags().String("target_ltv_cac", "", "LTV:CAC to reach, for the cost ceiling (above 0 to 100, default 3)")
	ltvPaybackCmd.Flags().StringP("limit", "l", "", "Rows per page (max 500)")
	ltvPaybackCmd.Flags().StringP("offset", "o", "", "Pagination offset")
	ltvCmd.AddCommand(ltvPaybackCmd)
	ltvPaybackCmd.AddCommand(ltvPaybackRefitCmd)
}

var ltvPaybackRefitCmd = &cobra.Command{
	Use:   "refit",
	Short: "Refit the payback model now",
	Long: "Fits the account's payback model now, as the daily maintenance does: the churn curve chosen by\n" +
		"backtest, the repeat-purchase model, each source's credibility weights, the first-week signals and the\n" +
		"corrections from past forecasts. It reads and stores on the server; the account's history never leaves the\n" +
		"install. With payback sharing switched on (the web UI's Shared Benchmarks page), the shared benchmark is read\n" +
		"and its median churn shown beside the fit; it is not blended into the churn curve (learning.shared_benchmark).\n" +
		"It has the maintenance's 45-second budget, and one fit of an account runs at a time (a second is refused).\n" +
		"`p202 ltv payback` then shows the fitted figures.",
	Example: "  p202 ltv payback refit\n  p202 ltv payback refit --json",
	Args:    cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		if api.StagedMode() {
			return validationError("--staged cannot apply to `%s`: a refit cannot be staged (it stores the account's model and the server records no proposal for it), so nothing was sent", cmd.CommandPath()).
				WithHint("Drop --staged to refit directly.")
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.PostUpdate("reports/payback/learning", nil, map[string]interface{}{})
		if err != nil {
			if api.MayHaveRun(err) {
				return withHint(err, "The fit may have been stored, or may still be running: `p202 ltv payback` shows the figures in use. Wait a minute before running it again. If it fails again, `p202 config test` checks the connection and `p202 system health` the server.")
			}
			var apiErr *api.APIError
			if errors.As(err, &apiErr) && apiErr.Status == 404 {
				return withHint(err, "POST /reports/payback/learning is served from Prosper202 1.9.81; upgrade the server.")
			}
			if errors.As(err, &apiErr) && refusalStatus(apiErr) == 409 {
				return withHint(err, "Another fit of this account is running (the message names it); run `p202 ltv payback refit` again once it ends, within a minute.")
			}
			return err
		}
		if err := renderWithColumns(data, []string{"status", "currency", "fitted_at", "fit_seconds"}, nil); err != nil {
			return err
		}
		noteForPeople(cmd, ltvPaybackRefitNote(data))
		return nil
	},
}

// ltvPaybackRefitNote is the line under a refit: the churn model chosen and
// why, and the track record.
func ltvPaybackRefitNote(data []byte) string {
	var resp struct {
		Data struct {
			ChurnModel *struct {
				Chosen string `json:"chosen"`
				Reason string `json:"reason"`
			} `json:"churn_model"`
			Backtest *struct {
				TrackRecord string `json:"track_record"`
			} `json:"backtest"`
		} `json:"data"`
	}
	if json.Unmarshal(data, &resp) != nil {
		return ""
	}
	var parts []string
	if m := resp.Data.ChurnModel; m != nil {
		parts = append(parts, "Churn model: "+m.Chosen+". "+m.Reason)
	}
	if b := resp.Data.Backtest; b != nil && b.TrackRecord != "" {
		parts = append(parts, "Track record: "+b.TrackRecord)
	}
	return strings.Join(parts, " ")
}
