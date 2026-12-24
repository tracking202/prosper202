package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"os"

	"github.com/spf13/cobra"

	"p202/internal/api"
	"p202/internal/output"
)

// lateSalesCurves are LagCurve::PRESETS: the delay assumed where too few
// sales were measured.
var lateSalesCurves = []string{"fast", "days", "trial", "long"}

// lateSalesBounds are ReportsController::lateSales()'s ranges.
var lateSalesBounds = []struct {
	flag, param string
	min, max    int
	what        string
}{
	{"days", "days", 1, 60, "recent days, today included"},
	{"horizon", "horizon", 3, 120, "days a click has to convert for its sales to count as final"},
	{"history", "history", 7, 365, "days of older clicks the delay curves are measured on"},
}

// The human views' columns.
var (
	lateSalesDayColumns    = []string{"date", "total_clicks", "total_cost", "sales_seen", "sales_expected", "sales_low", "sales_high", "cpa_seen", "cpa_expected", "roi_seen", "roi_expected"}
	lateSalesSourceColumns = []string{"source", "basis", "median_days", "days_to_90", "sales_seen", "sales_expected", "sales_low", "sales_high", "cpa_seen", "cpa_expected", "roi_seen", "roi_expected"}
)

var reportLateSalesCmd = &cobra.Command{
	Use:   "late-sales",
	Short: "Recent days' sales still to come, with cost per sale and ROI as expected",
	Long: "A click today may buy next week, so the last days' cost per sale reads too high and\n" +
		"their ROI too low until their sales are in. For each recent day (today included, in\n" +
		"the account's days) this gives the sales seen, the sales expected once the day's clicks\n" +
		"have had --horizon days to convert, a 10th-90th percentile range, and cost per sale and\n" +
		"ROI both ways. Each traffic source's delay is measured from its own clicks and sales over\n" +
		"the --history days before the horizon; a source with few sales leans on the account's\n" +
		"delay, and the account's on --fallback-curve (each curve's basis says which). A source\n" +
		"with no sale yet in the days is projected at its sales per click over the history. With\n" +
		"no history and clicks too young to measure their own rate, the expected figures are\n" +
		"empty (estimate_known false), never a 0 that reads as final.\n\n" +
		"The days end now, so it takes the report filters but not --period. The table is one row\n" +
		"per day then a Total; --by-source lists each traffic source with its delay. --json\n" +
		"answers everything the server serves (days, sources each with its days, the curves).\n\n" +
		"  p202 report late-sales\n" +
		"  p202 report late-sales --days 7 --by-source\n" +
		"  p202 report late-sales --ppc-network-id 3 --fallback-curve trial --json",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		params := map[string]string{}
		for _, f := range reportFilterFlags {
			if v := getStringFlagOrDefault(cmd, "report", f); v != "" {
				params[f] = v
			}
		}
		for _, b := range lateSalesBounds {
			if !cmd.Flags().Changed(b.flag) {
				continue
			}
			n, _ := cmd.Flags().GetInt(b.flag)
			if n < b.min || n > b.max {
				return validationError("invalid --%s %d; the %s, a whole number from %d to %d", b.flag, n, b.what, b.min, b.max)
			}
			params[b.param] = fmt.Sprint(n)
		}
		if v := enumValue(cmd, "fallback_curve"); v != "" {
			params["fallback_curve"] = v
		}
		bySource, _ := cmd.Flags().GetBool("by-source")
		if err := rejectMultiProfile(cmd); err != nil {
			return err
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("reports/late-sales", params)
		if err != nil {
			// The only 404 here is a server that predates the endpoint.
			var apiErr *api.APIError
			if errors.As(err, &apiErr) && apiErr.Status == 404 {
				return withHint(err, "This server has no GET /reports/late-sales (1.9.81 and later); upgrade it, or read the days as seen with `p202 report timeseries --group-by ppc_network`.")
			}
			return err
		}
		opts := renderOpts()
		if opts.JSON && !opts.NDJSON {
			return render(data)
		}
		var resp lateSalesAnswer
		if err := json.Unmarshal(data, &resp); err != nil {
			return fmt.Errorf("parsing the late sales report: %w", err)
		}
		rows, columns := resp.dayRows(), lateSalesDayColumns
		if bySource {
			rows, columns = resp.sourceRows(), lateSalesSourceColumns
		}
		flat := map[string]interface{}{"data": rows}
		if resp.Masked {
			flat["masked"] = true
		}
		encoded, err := json.Marshal(flat)
		if err != nil {
			return fmt.Errorf("encoding %d late sales rows: %w", len(rows), err)
		}
		if len(opts.Fields) == 0 && !opts.NDJSON {
			opts.Fields = columns
		}
		if err := output.RenderWith(encoded, opts); err != nil {
			return err
		}
		if !opts.NDJSON && !opts.Quiet {
			for _, note := range resp.notes() {
				fmt.Fprintln(os.Stderr, "Note: "+note)
			}
			if note := otherCurrenciesNote(data); note != "" {
				fmt.Fprintln(os.Stderr, "Note: "+note)
			}
		}
		return nil
	},
}

type lateSalesAnswer struct {
	Data struct {
		Days    []map[string]interface{} `json:"days"`
		Sources []struct {
			ID     *int64                 `json:"ppc_network_id"`
			Name   *string                `json:"ppc_network_name"`
			Curve  map[string]interface{} `json:"curve"`
			Totals map[string]interface{} `json:"totals"`
		} `json:"sources"`
		Totals map[string]interface{} `json:"totals"`
		Curve  struct {
			Basis           string       `json:"basis"`
			SalesMeasured   *json.Number `json:"sales_measured"`
			SalesAfterHoriz *json.Number `json:"sales_after_horizon"`
		} `json:"curve"`
	} `json:"data"`
	HorizonDays int  `json:"horizon_days"`
	Masked      bool `json:"masked"`
}

// dayRows: one row per day, oldest first, then the Total.
func (a lateSalesAnswer) dayRows() []map[string]interface{} {
	rows := append([]map[string]interface{}{}, a.Data.Days...)
	if a.Data.Totals != nil {
		total := map[string]interface{}{"date": "Total"}
		for k, v := range a.Data.Totals {
			total[k] = v
		}
		rows = append(rows, total)
	}
	return rows
}

// sourceRows: each traffic source's totals and its delay, as served (most
// still to come first), then the Total.
func (a lateSalesAnswer) sourceRows() []map[string]interface{} {
	var rows []map[string]interface{}
	for _, s := range a.Data.Sources {
		row := map[string]interface{}{"ppc_network_id": s.ID, "source": "[no traffic source]"}
		if s.Name != nil {
			row["source"] = *s.Name
		}
		for k, v := range s.Totals {
			row[k] = v
		}
		for _, k := range []string{"basis", "own_weight", "sales_measured", "median_days", "days_to_80", "days_to_90"} {
			row[k] = s.Curve[k]
		}
		rows = append(rows, row)
	}
	if a.Data.Totals != nil {
		total := map[string]interface{}{"source": "Total"}
		for k, v := range a.Data.Totals {
			total[k] = v
		}
		rows = append(rows, total)
	}
	return rows
}

// notes: what the human views cannot show and an agent should act on.
func (a lateSalesAnswer) notes() []string {
	var notes []string
	if known, ok := a.Data.Totals["estimate_known"].(bool); ok && !known {
		notes = append(notes, "some sales still to come are not known yet (their expected figures are empty): the older clicks are too few to measure a rate of sales per click (at least 3 sales, and a tenth as many clicks as these) and these clicks are too young to measure one; read them as seen, or widen --history if older clicks exist.")
	}
	if a.Data.Curve.Basis == "preset" {
		notes = append(notes, "no sale was measured in the history window, so the delay is the fallback curve's alone; pick the one that fits with --fallback-curve, or widen --history.")
	}
	if a.Data.Curve.SalesMeasured != nil && a.Data.Curve.SalesAfterHoriz != nil {
		within, _ := a.Data.Curve.SalesMeasured.Float64()
		after, _ := a.Data.Curve.SalesAfterHoriz.Float64()
		if after > 0 && after >= 0.05*(within+after) {
			notes = append(notes, fmt.Sprintf("%.0f of the measured sales came later than the %d-day horizon, which no day expects; a longer --horizon counts them.", after, a.HorizonDays))
		}
	}
	return notes
}

func init() {
	reportLateSalesCmd.Flags().Int("days", 14, "Recent days to project, today included (1-60)")
	reportLateSalesCmd.Flags().Int("horizon", 30, "Days a click has to convert for its sales to count as final (3-120)")
	reportLateSalesCmd.Flags().Int("history", 90, "Days of older clicks, ending --horizon days ago, the delay curves are measured on (7-365)")
	reportLateSalesCmd.Flags().String("fallback_curve", "", "The delay assumed where too few sales were measured (default days): {values}; fast = mostly the same day, days = within a few days, trial = trial to paid (about two weeks), long = a long sales cycle (about four weeks)")
	enumFlag(reportLateSalesCmd, "fallback_curve", newEnum(lateSalesCurves))
	reportLateSalesCmd.Flags().Bool("by-source", false, "One row per traffic source, with its delay, instead of one per day")
	addReportFilterFlags(reportLateSalesCmd)
	reportCmd.AddCommand(reportLateSalesCmd)
}
