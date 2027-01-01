package cmd

import (
	"encoding/json"
	"fmt"
	"sort"

	"p202/internal/api"
	"p202/internal/output"

	"github.com/spf13/cobra"
)

// dimensionFilterParam maps a breakdown dimension to the entity-filter param
// used to scope a second breakdown to one of its rows.
var dimensionFilterParam = map[string]string{
	"campaign":     "aff_campaign_id",
	"aff_network":  "aff_network_id",
	"ppc_account":  "ppc_account_id",
	"ppc_network":  "ppc_network_id",
	"landing_page": "landing_page_id",
	"country":      "country_id",
	"text_ad":      "text_ad_id",
	"region":       "region_id",
	"isp":          "isp_id",
	"browser":      "browser_id",
	"platform":     "platform_id",
	"device_type":  "device_type",
	"publisher":    "publisher_id",
	"agent":        "agent_id",
}

// crosstabRowDimensions are the dimensions with an id filter, the only
// ones a crosstab can fan out over, in breakdownDimensions order.
func crosstabRowDimensions() []string {
	var rows []string
	for _, d := range breakdownDimensions {
		if dimensionFilterParam[d] != "" {
			rows = append(rows, d)
		}
	}
	return rows
}

var reportCrosstabCmd = &cobra.Command{
	Use:   "crosstab",
	Short: "Two-dimension breakdown (e.g. traffic source × country) for one metric",
	Long: "Pivots one metric across two dimensions by fanning out a breakdown per row. Each cell is that breakdown's\n" +
		"figure for the column, as `report breakdown` shows it.\n" +
		"Rows: the --limit-rows with the highest --metric over every row; columns: up to 5000. truncated: true says more remain.\n" +
		"Example: report crosstab --rows ppc_account --cols country --metric profit --aff-campaign-id 90008",
	RunE: func(cmd *cobra.Command, args []string) error {
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		rowDim := resolveDimension(mustString(cmd, "rows"))
		colDim := resolveDimension(mustString(cmd, "cols"))
		metric := resolveMetric(mustString(cmd, "metric"))
		if rowDim == "" || colDim == "" {
			return validationError("--rows and --cols are required").WithHint("Pass two entity dimensions, e.g. --rows campaign --cols country.")
		}
		if metric == "" {
			metric = "total_net"
		}
		rowFilter := dimensionFilterParam[rowDim]
		if rowFilter == "" {
			return validationError("--rows %q can't be used as a crosstab axis (no id filter narrows a report to one of its rows)", rowDim)
		}
		limitRows, _ := cmd.Flags().GetInt("limit-rows")
		wantRows := limitRows
		if wantRows <= 0 || wantRows > breakdownReadRows {
			wantRows = breakdownReadRows
		}

		// The server ranks the rows by the metric over all of them; ranked
		// here, the first page by clicks was all a ranking saw.
		base := collectReportParams(cmd)
		base["breakdown"] = rowDim
		base["sort"], base["sort_dir"] = metric, "DESC"
		rowRows, rowsCut, err := fetchBreakdownRows(c, base, wantRows)
		if err != nil {
			return err
		}
		sortRowsBy(rowRows, metric, false)

		colSet := map[string]bool{}
		colsCut := 0
		// The cells with revenue in another currency: total_income leaves it out, and total_net, epc and roi are null.
		var mixed []map[string]interface{}
		matrix := make([]map[string]interface{}, 0, len(rowRows))
		for _, rr := range rowRows {
			rowID := fmt.Sprintf("%v", normalizeID(rr["id"]))
			params := collectReportParams(cmd)
			params["breakdown"] = colDim
			params[rowFilter] = rowID
			colRows, cut, err := fetchBreakdownRows(c, params, breakdownReadRows)
			if err != nil {
				// A row skipped here rendered as a pivot without it, which
				// reads as that row having no traffic.
				return fmt.Errorf("fetching %s for %s %s: %w", colDim, rowDim, rowID, err)
			}
			if cut {
				colsCut++
			}
			out := map[string]interface{}{rowDim: rr["name"]}
			for _, cr := range colRows {
				colName := fmt.Sprintf("%v", cr["name"])
				colSet[colName] = true
				// The breakdown's figure as the server sent it: rounded to 2 decimals, a $0.00125 avg_cpc read 0.
				out[colName] = cr[metric]
				if others := cr[summaryOtherCurrenciesField]; hasOtherMoney(others) {
					mixed = append(mixed, map[string]interface{}{"row": rr["name"], "col": cr["name"], summaryOtherCurrenciesField: others})
				}
			}
			matrix = append(matrix, out)
		}

		// Stable column order for the pivot.
		cols := make([]string, 0, len(colSet))
		for c := range colSet {
			cols = append(cols, c)
		}
		sort.Strings(cols)
		opts := renderOpts()
		// A column is named by its value, so the metric says what the cells are.
		opts.Kinds = inMetricUnit(metric, cols...)
		if len(opts.Fields) == 0 {
			opts.Fields = append([]string{rowDim}, cols...)
		}
		answer := map[string]interface{}{"data": matrix, "truncated": rowsCut || colsCut > 0}
		if len(mixed) > 0 {
			answer["cells_in_other_currencies"] = mixed
		}
		out, err := json.Marshal(answer)
		if err != nil {
			return fmt.Errorf("encoding crosstab matrix: %w", err)
		}
		if err := output.RenderWith(out, opts); err != nil {
			return err
		}
		if len(mixed) > 0 {
			what := ""
			switch metric {
			case "total_income":
				what = "leave it out"
			case "total_net", "epc", "roi":
				what = "are empty, which is not \"no traffic\""
			}
			if what != "" {
				noteForPeople(cmd, fmt.Sprintf("Note: %d cell(s) also earned in another currency, which nothing converts: they %s. --json lists them in cells_in_other_currencies.", len(mixed), what))
			}
		}
		switch {
		case rowsCut && wantRows == limitRows:
			noteForPeople(cmd, fmt.Sprintf("Note: these are the %d %s rows with the highest %s; more remain. "+
				"--limit-rows sets how many (one request each; 0 for up to %d).", len(rowRows), rowDim, metric, breakdownReadRows))
		case rowsCut:
			noteForPeople(cmd, coversFirstRowsNote(rowDim, "highest "+metric+" first"))
		}
		if colsCut > 0 {
			noteForPeople(cmd, fmt.Sprintf("Note: for %d of these rows, %s has more than %d values; their columns cover the %d with the most clicks. "+
				"Narrow the window (--period, --time-from/--time-to) or add a filter to cover every value.", colsCut, colDim, breakdownReadRows, breakdownReadRows))
		}
		return nil
	},
}

func init() {
	addReportFilters(reportCrosstabCmd)
	reportCrosstabCmd.Flags().String("rows", "", "Row dimension (one with an id filter): {values}")
	enumFlag(reportCrosstabCmd, "rows", newEnum(crosstabRowDimensions(), enumAliases(dimensionAliases), enumFoldCase()))
	reportCrosstabCmd.Flags().String("cols", "", "Column dimension")
	enumFlag(reportCrosstabCmd, "cols", dimensionEnum(breakdownDimensions))
	reportCrosstabCmd.Flags().String("metric", "total_net", "Metric to pivot")
	enumFlag(reportCrosstabCmd, "metric", metricEnum(metricColumns))
	reportCrosstabCmd.Flags().Int("limit-rows", 20, "Rows to show, highest --metric first (one request each; 0 for up to 5000)")
	reportCmd.AddCommand(reportCrosstabCmd)
}
