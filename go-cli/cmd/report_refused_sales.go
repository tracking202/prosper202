package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"os"
	"strconv"

	"github.com/spf13/cobra"

	"p202/internal/api"
)

// refusedSalesMaxLimit is RefusedSalesController::MAX_ROWS.
const refusedSalesMaxLimit = 5000

var reportRefusedSalesCmd = &cobra.Command{
	Use:   "refused-sales",
	Short: "Sales from visitors who refused tracking",
	Long: "How many sales your pixels reported for visitors who refused tracking, and their amount,\n" +
		"by day (in your account's time zone) and the campaign the pixel names. Nothing about the\n" +
		"visitor is kept, so these sales are in no other report and belong to no ad, click or\n" +
		"traffic source; do not add them to a source's results. A visitor who reloads the\n" +
		"thank-you page is counted again. without_amount counts the sales whose pixel sent no\n" +
		"amount and named no campaign to take one from.\n\n" +
		"With no window it covers all time.",
	Example: "  p202 report refused-sales --period last30\n" +
		"  p202 report refused-sales --aff-campaign-id 12 --time-from 2026-12-01 --json",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		params := map[string]string{}
		for _, name := range append(append([]string{}, reportWindowFlags...), "aff_campaign_id") {
			if v := getStringFlagOrDefault(cmd, "report", name); v != "" {
				params[name] = v
			}
		}
		if v, _ := cmd.Flags().GetString("limit"); v != "" {
			if n, err := strconv.Atoi(v); err != nil || n < 1 || n > refusedSalesMaxLimit || strconv.Itoa(n) != v {
				return validationError("--limit must be a whole number from 1 to %d, got %q", refusedSalesMaxLimit, v).
					WithHint("Omit --limit for the newest 500 rows, or narrow the window with --period or --time-from/--time-to.")
			}
			params["limit"] = v
		}
		if err := rejectMultiProfile(cmd); err != nil {
			return err
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("reports/refused-sales", params)
		if err != nil {
			var apiErr *api.APIError
			if errors.As(err, &apiErr) && apiErr.Status == http.StatusNotFound && !c.SupportsCapability("features", "report_refused_sales") {
				return withHint(err, "This server has no GET /reports/refused-sales (capabilities features.report_refused_sales, 1.9.83 and later): upgrade Prosper202 to count the sales of visitors who refuse.")
			}
			return err
		}
		if err := render(data); err != nil {
			return err
		}
		opts := renderOpts()
		if opts.JSON || opts.NDJSON || opts.Quiet {
			return nil
		}
		var answer refusedSalesAnswer
		if err := json.Unmarshal(data, &answer); err != nil {
			return fmt.Errorf("parsing the refused sales report: %w", err)
		}
		for _, line := range answer.lines() {
			fmt.Fprintln(os.Stderr, line)
		}
		return nil
	},
}

// refusedSalesAnswer is what the human view reads of GET /reports/refused-sales's answer.
type refusedSalesAnswer struct {
	Data   []json.RawMessage `json:"data"`
	Totals []struct {
		Currency      *string     `json:"currency"`
		Sales         int64       `json:"sales"`
		WithoutAmount int64       `json:"without_amount"`
		Amount        json.Number `json:"amount"`
	} `json:"totals"`
	Truncated bool `json:"truncated"`
}

func (a refusedSalesAnswer) lines() []string {
	var out []string
	for _, t := range a.Totals {
		line := fmt.Sprintf("Sales from visitors who refused tracking: %d", t.Sales)
		if t.Sales > t.WithoutAmount {
			currency := "(currency not recorded)"
			if t.Currency != nil {
				currency = *t.Currency
			}
			line += fmt.Sprintf(", %s %s", t.Amount, currency)
		}
		if t.WithoutAmount > 0 {
			line += fmt.Sprintf(" (%d with no amount)", t.WithoutAmount)
		}
		out = append(out, line)
	}
	if a.Truncated {
		out = append(out, fmt.Sprintf("Note: only the newest %d rows are listed; the totals cover the whole window. Raise --limit (up to %d) or narrow the window.", len(a.Data), refusedSalesMaxLimit))
	}
	if len(a.Totals) > 0 {
		out = append(out, "Note: these are in no other report, and no ad or traffic source can be credited with them.")
	}
	return out
}

func init() {
	reportRefusedSalesCmd.Flags().StringP("period", "p", "", "Period")
	enumFlag(reportRefusedSalesCmd, "period", newEnum(reportPeriods))
	reportRefusedSalesCmd.Flags().String("time_from", "", "First day (2026-10-01, in the account's timezone); a time counts as its whole day")
	reportRefusedSalesCmd.Flags().String("time_to", "", "Last day, inclusive (2026-10-31); a time counts as its whole day")
	reportRefusedSalesCmd.Flags().String("aff_campaign_id", "", "Only the sales whose pixel named this campaign (from `p202 campaign list`)")
	reportRefusedSalesCmd.Flags().String("limit", "", "How many rows, 1 to 5000 (default 500)")
	reportCmd.AddCommand(reportRefusedSalesCmd)
}
