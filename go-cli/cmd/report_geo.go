package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"math"
	"regexp"
	"strconv"
	"strings"

	"p202/internal/api"
	"p202/internal/output"

	"github.com/spf13/cobra"
)

// geoLevels and geoMetrics are ReportsController::GEO_LEVELS and GeoConfidence::METRICS.
var (
	geoLevels  = []string{"country", "region", "city"}
	geoMetrics = []string{"cpa", "roas"}
)

// geoExports are the lists GET /reports/geo answers under `exports`, flag value to answer key, in print order.
var geoExports = []struct{ value, key, title string }{
	{"google-ads", "google_ads", "Google Ads location bid adjustments"},
	{"microsoft-ads", "microsoft_ads", "Microsoft Advertising location bid adjustments"},
	{"exclusions", "exclusions", "Locations to exclude"},
	{"budget-moves", "budget_moves", "Budget moves (Meta, TikTok and other platforms without location bids)"},
}

// geoTargetPattern is what the server's geoTarget() reads: up to 12 digits, up to 6 decimals.
var geoTargetPattern = regexp.MustCompile(`^[0-9]{1,12}(\.[0-9]{1,6})?$`)

// geoTableFields are the columns a table shows: the judgement, then the figures it rests on.
var geoTableFields = []string{"location", "class", "bid_adjustment", "chance_beats_target", "estimate", "estimate_low", "estimate_high", "seen", "total_cost", "kept_sales", "sales_to_come", "call_at", "call_toward", "stop_at"}

// geoCompares are the values --compare takes: the window before, judged against this one's target.
var geoCompares = []string{"previous"}

var reportGeoCmd = &cobra.Command{
	Use:   "geo",
	Short: "How sure each location's results are, and its bid change",
	Long: "Judges each country, region or city with cost or a sale in the window against a target cost per sale\n" +
		"(--metric cpa) or return on spend (--metric roas). A location's own figure is shrunk by how much it has seen\n" +
		"toward its country's (a region or city) or the account's (a country), so a few lucky sales are not read as a\n" +
		"winner, and sales that vary more than a steady rate from day to day count for less (model.dispersion):\n" +
		"estimate, with a 10th-90th percentile range, and chance_beats_target. Each gets a class: scale (80% sure or more it beats the target by 5% or more,\n" +
		"with a bid increase up to --max-increase percent), pull (80% sure or more it misses by 5% or more, with a\n" +
		"bid cut; 5% is half the smallest bid change, so a keep can show a chance of 80% or more), exclude (90% sure\n" +
		"it misses, with enough seen), early (too little seen to judge: no estimate when no cost is recorded) or\n" +
		"keep. Below 10 sales in the account every location is early, and the prior is worth at least 5 sales.\n" +
		"A keep or early location carries a test budget: stop_at, the most it can spend with no further sale before\n" +
		"it is pulled back, and call_at, about where its pace so far calls it (call_toward: scale or pull), each its\n" +
		"total spend in the window. totals.move_to_scale prices the spend on pull and exclude locations at the\n" +
		"winners' pace: likely_sales (likely_income under roas) with a 10th-90th percentile range. These count\n" +
		"sales still to come, so read them beside sales plus sales_to_come (income plus income_to_come).\n" +
		"A bid change is (performance - 1) / performance, where the next dollar there just earns the target: a\n" +
		"location 50% ahead gets +35% (a third, rounded to 5 points), one at two thirds of the target -50%.\n" +
		"Under roas a location with fewer than 10 sales is never scaled (its sale value rests on too few sales):\n" +
		"it is judged at the higher of its own sale value and the account's, so a pull or exclude still holds. Its\n" +
		"chance and range also carry the doubt in its sale value, a sale taken to stray as order values do.\n\n" +
		"Locations are judged on the sales kept after refunds (kept_sales; refunded_sales beside it). Cost from the\n" +
		"last 30 days counts only by the share whose sales have had time to arrive (arrived), read from how long\n" +
		"sales took over the 90 days before, so a location bought yesterday is not pulled back for sales it cannot\n" +
		"have yet; sales_to_come is what that cost will still bring. The note under the table says when the cost is\n" +
		"one set CPC rather than what was paid, when cost is recorded only on sales (most of it: not judged), when\n" +
		"the GeoIP database is old and when a proxy nobody listed is placing visitors at its own address.\n\n" +
		"The target is break-even where the sales carry income (a cost per sale of the average sale value, a return\n" +
		"of 1) and the account's own where they carry none, unless --target sets one (model.target_basis: break_even,\n" +
		"account or set). Traffic GeoIP could not place\n" +
		"is summed apart (unplaced) and judged nowhere. --compare previous adds each location's class in the window\n" +
		"before (previous_class, judged against this window's target; null with no traffic then).\n\n" +
		"--export prints the lists to paste: google-ads or microsoft-ads location bid adjustments, exclusions, or\n" +
		"budget-moves for platforms without location bids (Meta, TikTok); all prints each. A bid adjustment is the\n" +
		"change from the location's bid now and an upload replaces its adjustment, so where it has one enter\n" +
		"(1 + now) x (1 + change) - 1. A city with no region in a country with regions (ambiguous) is left out of\n" +
		"the lists, and when the cost is more than one traffic source account's there are none (--ppc-account-id\n" +
		"for one account's). Nothing is changed on any platform.",
	Example: "  p202 report geo --period last30\n" +
		"  p202 report geo --level region --metric roas --target 2.5\n" +
		"  p202 report geo --period last30 --export google-ads\n" +
		"  p202 report geo --period last7 --compare previous",
	RunE: func(cmd *cobra.Command, args []string) error {
		params, err := geoParams(cmd)
		if err != nil {
			return err
		}
		export := enumValue(cmd, "export")
		client, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		if err := rejectMultiProfile(cmd); err != nil {
			return err
		}
		data, err := client.Get("reports/geo", params)
		if err != nil {
			return geoRequestError(client, err)
		}
		if jsonOutput || ndjsonOutput {
			return render(data)
		}
		var answer geoAnswer
		dec := json.NewDecoder(strings.NewReader(string(data)))
		dec.UseNumber()
		if err := dec.Decode(&answer); err != nil || answer.Level == "" {
			if err == nil {
				err = errors.New("no level")
			}
			return &CLIError{Category: "server", ExitCode: ExitServer, Cause: err,
				Message: fmt.Sprintf("the geo report could not be read (%v)", err),
				Hint:    "The server answered something other than a geo report. Check it with `p202 system health`, or read the answer with --json."}
		}
		if export != "" {
			return printGeoExports(cmd.OutOrStdout(), cmd.ErrOrStderr(), answer, export)
		}
		table := data
		if !wideOutput && strings.TrimSpace(fieldsFlag) == "" {
			if table, err = geoTableRows(data); err != nil {
				return err
			}
		}
		kinds := map[string]output.Kind{}
		if answer.Model != nil {
			kinds = inMetricUnit(answer.Model.Metric, "estimate", "estimate_low", "estimate_high", "seen")
		}
		kinds["call_at"], kinds["stop_at"] = output.KindMoney, output.KindMoney
		if err := renderWithKinds(table, kinds); err != nil {
			return err
		}
		noteForPeople(cmd, geoSummaryNote(answer))
		return nil
	},
}

// geoParams reads the window, the filters and the command's own flags into the request, refusing what the server
// would refuse before any request is made.
func geoParams(cmd *cobra.Command) (map[string]string, error) {
	params := collectReportParams(cmd)
	for _, name := range []string{"level", "metric", "compare"} {
		if v := enumValue(cmd, name); v != "" {
			params[name] = v
		}
	}
	if cmd.Flags().Changed("target") {
		v, _ := cmd.Flags().GetString("target")
		v = strings.TrimSpace(v)
		if !geoTargetPattern.MatchString(v) || strings.Trim(strings.ReplaceAll(v, ".", ""), "0") == "" {
			return nil, validationError("invalid --target %q: a number above 0, with up to 6 decimals: the cost per sale to beat (--metric cpa) or income per unit of cost (--metric roas)", v).
				WithHint("Pass a plain number such as 25 or 2.5, with no currency sign or %% sign; leave --target out to judge against break-even, or the account's own where sales carry no income.")
		}
		params["target"] = v
	}
	if cmd.Flags().Changed("max-increase") {
		v, _ := cmd.Flags().GetString("max-increase")
		v = strings.TrimSpace(v)
		n, err := strconv.Atoi(v)
		if !isAllDigits(v) || err != nil || n < 10 || n > 300 {
			return nil, validationError("invalid --max-increase %q: a whole number of percent from 10 to 300", v).
				WithHint("--max-increase 50 lets a sure winner's bid rise by up to +50%% (the default).")
		}
		params["max_increase"] = v
	}
	return params, nil
}

// geoRequestError names the upgrade when the server has no geo report.
func geoRequestError(c *api.Client, err error) error {
	var apiErr *api.APIError
	if errors.As(err, &apiErr) && apiErr.Status == 404 && !c.SupportsCapability("features", "report_geo") && c.CapabilitiesError() == nil {
		return withHint(err, "This server has no geo report (capabilities features.report_geo): upgrade Prosper202 to 1.9.81 or later. `p202 report breakdown --breakdown country` lists each country's figures without the odds.")
	}
	if errors.As(err, &apiErr) && apiErr.Status == 422 && apiErr.FieldErrors["compare"] != "" {
		return withHint(err, "--compare previous steps back from a window with both ends: add --period (last7, last30, thismonth, ...) or --time-from and --time-to; alltime has no window before it.")
	}
	return err
}

// geoAnswer is the part of GET /reports/geo the command reads for people; --json passes the whole answer on.
type geoAnswer struct {
	Currency         string  `json:"currency"`
	Level            string  `json:"level"`
	Judged           bool    `json:"judged"`
	NotJudgedBecause *string `json:"not_judged_because"`
	Model            *struct {
		Metric    string       `json:"metric"`
		Target    json.Number  `json:"target"`
		TargetSet bool         `json:"target_set"`
		Basis     string       `json:"target_basis"`
		Arrived   *json.Number `json:"arrived"`
	} `json:"model"`
	Totals *struct {
		Classes map[string]struct {
			Locations int         `json:"locations"`
			Cost      json.Number `json:"cost"`
		} `json:"classes"`
		PullAndExcludeCost       json.Number `json:"pull_and_exclude_cost"`
		PullAndExcludeNotEarning json.Number `json:"pull_and_exclude_not_earning"`
		MoveToScale              *struct {
			Spend            json.Number  `json:"spend"`
			Sales            json.Number  `json:"sales"`
			SalesToCome      *json.Number `json:"sales_to_come"`
			Income           *json.Number `json:"income"`
			IncomeToCome     *json.Number `json:"income_to_come"`
			LikelySales      json.Number  `json:"likely_sales"`
			LikelySalesLow   json.Number  `json:"likely_sales_low"`
			LikelySalesHigh  json.Number  `json:"likely_sales_high"`
			LikelyIncome     *json.Number `json:"likely_income"`
			LikelyIncomeLow  *json.Number `json:"likely_income_low"`
			LikelyIncomeHigh *json.Number `json:"likely_income_high"`
		} `json:"move_to_scale"`
	} `json:"totals"`
	Data []struct {
		Class         *string `json:"class"`
		PreviousClass *string `json:"previous_class"`
	} `json:"data"`
	Previous *struct {
		Judged           bool    `json:"judged"`
		NotJudgedBecause *string `json:"not_judged_because"`
	} `json:"previous"`
	Unplaced struct {
		Locations int         `json:"locations"`
		Clicks    int         `json:"total_clicks"`
		Cost      json.Number `json:"total_cost"`
	} `json:"unplaced"`
	CostBasis *struct {
		FlatCPCShare    json.Number `json:"flat_cpc_share"`
		OnSalesShare    json.Number `json:"on_sales_share"`
		FlatCPCAccounts []struct {
			ID   int         `json:"id"`
			Name *string     `json:"name"`
			CPC  json.Number `json:"cpc"`
		} `json:"flat_cpc_accounts"`
	} `json:"cost_basis"`
	Placement *struct {
		GeoIP *struct {
			Warning *string `json:"warning"`
		} `json:"geoip"`
		ProxyWarning *string `json:"proxy_warning"`
	} `json:"placement"`
	Exports                map[string]*string `json:"exports"`
	ExportsWithheldBecause *string            `json:"exports_withheld_because"`
}

// geoTableRows keeps a table to the columns that judge a location; --wide or --fields shows the rest.
func geoTableRows(data []byte) ([]byte, error) {
	var answer map[string]interface{}
	dec := json.NewDecoder(strings.NewReader(string(data)))
	dec.UseNumber()
	if err := dec.Decode(&answer); err != nil {
		return nil, err
	}
	rows, _ := answer["data"].([]interface{})
	trimmed := make([]map[string]interface{}, 0, len(rows))
	for _, r := range rows {
		row, _ := r.(map[string]interface{})
		out := make(map[string]interface{}, len(geoTableFields)+1)
		for _, f := range geoTableFields {
			out[f] = row[f]
		}
		if v, ok := row["previous_class"]; ok {
			out["previous_class"] = v
		}
		trimmed = append(trimmed, out)
	}
	answer["data"] = trimmed
	return json.Marshal(answer)
}

// geoCount is a count the server sent, rounded to a whole number; the server's own text when it isn't a number.
func geoCount(n json.Number) string {
	f, err := n.Float64()
	if err != nil {
		return n.String()
	}
	return strconv.FormatFloat(math.Round(f), 'f', 0, 64)
}

// geoAtLeastOne reports whether a sent amount rounds to one or more (a sale, or a unit of money).
func geoAtLeastOne(n *json.Number) bool {
	if n == nil {
		return false
	}
	f, err := n.Float64()
	return err == nil && math.Round(f) >= 1
}

// geoShare is a share of the cost the server sent, as a whole percent; ok is false when it isn't a number.
func geoShare(n json.Number) (pct int, ok bool) {
	f, err := n.Float64()
	if err != nil {
		return 0, false
	}
	return int(math.Round(f * 100)), true
}

// geoAccuracyNotes say what the figures rest on, when it is something to weigh: recent cost whose sales are still
// coming, a cost that is a set CPC or recorded only on sales, an old GeoIP database and an unlisted proxy.
func geoAccuracyNotes(a geoAnswer) []string {
	var parts []string
	if a.Judged && a.Model != nil && a.Model.Arrived != nil {
		if pct, ok := geoShare(*a.Model.Arrived); ok && pct < 95 {
			parts = append(parts, fmt.Sprintf("Only %d%% of the cost has had time to bring its sales in; each location counts only that part.", pct))
		}
	}
	if b := a.CostBasis; b != nil {
		if pct, ok := geoShare(b.FlatCPCShare); ok && pct >= 5 {
			names := make([]string, 0, len(b.FlatCPCAccounts))
			for _, acct := range b.FlatCPCAccounts {
				name := fmt.Sprintf("account %d", acct.ID)
				if acct.Name != nil && *acct.Name != "" {
					name = *acct.Name
				}
				names = append(names, fmt.Sprintf("%s at %s", name, botClickMoney(acct.CPC, a.Currency)))
			}
			parts = append(parts, fmt.Sprintf("%d%% of the cost is one set CPC on every click (%s), a price set in Prosper202 rather than what was paid.", pct, strings.Join(names, ", ")))
		}
		if pct, ok := geoShare(b.OnSalesShare); ok && pct >= 5 && a.Judged {
			parts = append(parts, fmt.Sprintf("%d%% of the cost is recorded only on clicks with a sale, so those locations pay only when they sell.", pct))
		}
	}
	if p := a.Placement; p != nil {
		if p.GeoIP != nil && p.GeoIP.Warning != nil && *p.GeoIP.Warning != "" {
			parts = append(parts, *p.GeoIP.Warning)
		}
		if p.ProxyWarning != nil && *p.ProxyWarning != "" {
			parts = append(parts, *p.ProxyWarning)
		}
	}
	return parts
}

// geoSummaryNote is the line under the table: the target, what to scale, what to pull, and what was not judged.
func geoSummaryNote(a geoAnswer) string {
	var parts []string
	if !a.Judged || a.Model == nil || a.Totals == nil {
		why := "nothing to judge"
		if a.NotJudgedBecause != nil && *a.NotJudgedBecause != "" {
			why = *a.NotJudgedBecause
		}
		parts = append(parts, "Not judged: "+why)
	} else {
		target := botClickMoney(a.Model.Target, a.Currency) + " per sale"
		if a.Model.Metric == "roas" {
			target = a.Model.Target.String() + "x return"
		}
		whose := "the account's own"
		if a.Model.TargetSet {
			whose = "as set"
		} else if a.Model.Basis == "break_even" {
			whose = "break-even: a sale costs what it earns"
		}
		scale := a.Totals.Classes["scale"]
		parts = append(parts, fmt.Sprintf("Target: %s (%s). Scale %d location(s) (%s spend); pull or exclude %d (%s spend, %s of it not earning).",
			target, whose, scale.Locations, botClickMoney(scale.Cost, a.Currency),
			a.Totals.Classes["pull"].Locations+a.Totals.Classes["exclude"].Locations,
			botClickMoney(a.Totals.PullAndExcludeCost, a.Currency), botClickMoney(a.Totals.PullAndExcludeNotEarning, a.Currency)))
		if m := a.Totals.MoveToScale; m != nil {
			if a.Model.Metric == "roas" && m.Income != nil && m.LikelyIncome != nil && m.LikelyIncomeLow != nil && m.LikelyIncomeHigh != nil {
				toCome := ""
				if geoAtLeastOne(m.IncomeToCome) {
					toCome = fmt.Sprintf(" (about %s more still to come)", botClickMoney(*m.IncomeToCome, a.Currency))
				}
				parts = append(parts, fmt.Sprintf("The %s on pull and exclude locations earned %s%s; at the winners' pace it would likely have earned %s (%s to %s).",
					botClickMoney(m.Spend, a.Currency), botClickMoney(*m.Income, a.Currency), toCome, botClickMoney(*m.LikelyIncome, a.Currency), botClickMoney(*m.LikelyIncomeLow, a.Currency), botClickMoney(*m.LikelyIncomeHigh, a.Currency)))
			} else {
				toCome := ""
				if geoAtLeastOne(m.SalesToCome) {
					toCome = fmt.Sprintf(" (about %s more still to come)", geoCount(*m.SalesToCome))
				}
				parts = append(parts, fmt.Sprintf("The %s on pull and exclude locations bought %s sale(s)%s; at the winners' pace it would likely have bought %s (%s to %s).",
					botClickMoney(m.Spend, a.Currency), geoCount(m.Sales), toCome, geoCount(m.LikelySales), geoCount(m.LikelySalesLow), geoCount(m.LikelySalesHigh)))
			}
		}
		if a.Previous != nil && a.Previous.Judged {
			changed := 0
			for _, r := range a.Data {
				if r.Class != nil && r.PreviousClass != nil && *r.Class != *r.PreviousClass {
					changed++
				}
			}
			parts = append(parts, fmt.Sprintf("%d location(s) changed class since the window before.", changed))
		} else if a.Previous != nil {
			why := "nothing to judge"
			if a.Previous.NotJudgedBecause != nil && *a.Previous.NotJudgedBecause != "" {
				why = *a.Previous.NotJudgedBecause
			}
			parts = append(parts, "The window before was not judged: "+why)
		}
		if a.ExportsWithheldBecause != nil && *a.ExportsWithheldBecause != "" {
			parts = append(parts, "No lists to paste: "+*a.ExportsWithheldBecause)
		} else if a.Totals.Classes["scale"].Locations+a.Totals.Classes["pull"].Locations+a.Totals.Classes["exclude"].Locations > 0 {
			parts = append(parts, "Lists to paste: add --export google-ads, microsoft-ads, exclusions, budget-moves or all.")
		}
	}
	if a.Unplaced.Locations > 0 {
		parts = append(parts, fmt.Sprintf("Traffic GeoIP could not place (%d clicks, %s spend) is not judged.", a.Unplaced.Clicks, botClickMoney(a.Unplaced.Cost, a.Currency)))
	}
	parts = append(parts, geoAccuracyNotes(a)...)
	return strings.Join(parts, " ")
}

// printGeoExports prints one list as bare text to paste, or every list under its title for all. An empty list
// prints nothing on stdout and says why on stderr.
func printGeoExports(w, errw io.Writer, a geoAnswer, which string) error {
	if !a.Judged {
		why := "nothing to judge"
		if a.NotJudgedBecause != nil && *a.NotJudgedBecause != "" {
			why = *a.NotJudgedBecause
		}
		_, err := fmt.Fprintln(errw, "No lists: the locations were not judged ("+why+").")
		return err
	}
	if a.ExportsWithheldBecause != nil && *a.ExportsWithheldBecause != "" {
		_, err := fmt.Fprintln(errw, "No lists: "+*a.ExportsWithheldBecause)
		return err
	}
	var b strings.Builder
	for _, e := range geoExports {
		if which != "all" && which != e.value {
			continue
		}
		text := a.Exports[e.key]
		if which != "all" {
			if text == nil || *text == "" {
				_, err := fmt.Fprintf(errw, "Nothing for %s: no location in the classes it lists.\n", e.title)
				return err
			}
			_, err := io.WriteString(w, *text+"\n")
			return err
		}
		if text == nil || *text == "" {
			continue
		}
		fmt.Fprintf(&b, "== %s\n%s\n\n", e.title, *text)
	}
	if b.Len() == 0 {
		_, err := fmt.Fprintln(errw, "No lists: no location is sure enough to scale, pull or exclude.")
		return err
	}
	_, err := io.WriteString(w, strings.TrimRight(b.String(), "\n")+"\n")
	return err
}

func init() {
	addReportFilters(reportGeoCmd)
	reportGeoCmd.Flags().String("level", "country", "Which locations to judge: {values}")
	enumFlag(reportGeoCmd, "level", newEnum(geoLevels, enumFoldCase()))
	reportGeoCmd.Flags().String("metric", "cpa", "What to judge: {values} (cpa: cost per sale; roas: income per unit of cost)")
	enumFlag(reportGeoCmd, "metric", newEnum(geoMetrics, enumFoldCase()))
	reportGeoCmd.Flags().String("target", "", "The cost per sale (cpa) or return (roas) to beat; break-even when left out, or the account's own where sales carry no income")
	reportGeoCmd.Flags().String("max-increase", "", "The largest bid increase, in percent, 10 to 300 (default 50)")
	reportGeoCmd.Flags().String("compare", "", "Add each location's class in the window before: {values}")
	enumFlag(reportGeoCmd, "compare", newEnum(geoCompares, enumFoldCase()))
	exportValues := make([]string, 0, len(geoExports)+1)
	for _, e := range geoExports {
		exportValues = append(exportValues, e.value)
	}
	reportGeoCmd.Flags().String("export", "", "Print a list to paste instead of the table: {values}")
	enumFlag(reportGeoCmd, "export", newEnum(append(exportValues, "all"), enumFoldCase()))
	reportCmd.AddCommand(reportGeoCmd)
}
