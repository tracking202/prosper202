package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"strconv"
	"strings"
	"unicode/utf8"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

const (
	// accountHealthMaxBytes is AccountHealthController::MAX_EXPORT_BYTES.
	accountHealthMaxBytes = 4_194_304
	// ppc_network_id and ppc_account_id are MEDIUMINT UNSIGNED columns.
	accountHealthMaxID = 16_777_215
)

// accountHealthCheck is the part of POST /reports/account-health's answer the text output prints.
type accountHealthCheck struct {
	Data struct {
		Score      *int    `json:"score"`
		RawScore   *int    `json:"raw_score"`
		Grade      *string `json:"grade"`
		MinChecks  int     `json:"min_checks"`
		Checked    int     `json:"checked"`
		Total      int     `json:"total"`
		Pass       int     `json:"pass"`
		Review     int     `json:"review"`
		Fix        int     `json:"fix"`
		NotChecked int     `json:"not_checked"`
		Currency   string  `json:"currency"`
		Totals     struct {
			Cost              *json.Number `json:"cost"`
			Conversions       *json.Number `json:"conversions"`
			CostPerConversion *json.Number `json:"cost_per_conversion"`
			From              *string      `json:"from"`
		} `json:"totals"`
		Skipped []struct {
			What  string `json:"what"`
			Count int    `json:"count"`
		} `json:"skipped"`
		Tracked *struct {
			TrafficSource struct {
				Name string `json:"name"`
			} `json:"traffic_source"`
			PpcAccount *struct {
				Name string `json:"name"`
				From string `json:"from"`
			} `json:"ppc_account"`
			Keywords struct {
				Matched         int  `json:"matched"`
				InSeveralPlaces int  `json:"in_several_places"`
				TooFewClicks    int  `json:"too_few_clicks"`
				TooManyClicks   int  `json:"too_many_clicks"`
				NotFound        int  `json:"not_found"`
				Truncated       bool `json:"truncated"`
			} `json:"keywords"`
			Clicks struct {
				Google     *json.Number `json:"google"`
				Prosper202 *json.Number `json:"prosper202"`
			} `json:"clicks"`
			Campaigns struct {
				ByUtm      int `json:"matched_by_utm_campaign"`
				ByKeywords int `json:"matched_by_keywords"`
				NotMatched int `json:"not_matched"`
			} `json:"campaigns"`
			Conversions struct {
				Google                 *json.Number `json:"google"`
				Used                   *json.Number `json:"used"`
				RevenueCurrency        string       `json:"revenue_currency"`
				RevenueCurrencyMatches *bool        `json:"revenue_currency_matches"`
			} `json:"conversions"`
			Window struct {
				TimeZone            string       `json:"time_zone"`
				TimeZoneFrom        string       `json:"time_zone_from"`
				SalesArrivedShare   *json.Number `json:"sales_arrived_share"`
				DelayBasis          string       `json:"delay_basis"`
				SalesMayStillArrive bool         `json:"sales_may_still_arrive"`
			} `json:"window"`
		} `json:"tracked"`
		FixList *string `json:"fix_list"`
	} `json:"data"`
}

// accountHealthBody builds the request from the flags, refusing what the server would refuse before any request is
// made. The report defaults in the config are not read: a default traffic source would quietly change whose sales
// the waste is judged on.
func accountHealthBody(cmd *cobra.Command) (map[string]interface{}, error) {
	file, _ := cmd.Flags().GetString("file")
	export, _ := cmd.Flags().GetString("export")
	fileSet, exportSet := cmd.Flags().Changed("file"), cmd.Flags().Changed("export")
	if fileSet && exportSet {
		return nil, validationError("--file and --export both give the export: pass one").
			WithHint("Use --file for a saved export and --export for its text.")
	}
	if !exportSet && strings.TrimSpace(file) == "" {
		return nil, validationError("--file is required: the Google Ads export to check").
			WithHint("Download the campaign, keyword, negative keyword, ad and search terms reports from Google Ads (or one Google Ads Editor export) and pass --file export.csv, - to read it from stdin, or --export with its text.")
	}
	body := map[string]interface{}{}
	ids := map[string]int{}
	for _, f := range []struct{ name, what string }{
		{"ppc_network_id", "a traffic source id, from `p202 ppc-network list`"},
		{"ppc_account_id", "a traffic source account id, from `p202 ppc-account list`"},
	} {
		raw, _ := cmd.Flags().GetString(f.name)
		if !cmd.Flags().Changed(f.name) {
			continue
		}
		n, err := strconv.Atoi(strings.TrimSpace(raw))
		if err != nil || n < 1 || n > accountHealthMaxID {
			return nil, validationError("--%s %q is not %s (1 to %d)", healthFlag(f.name), raw, f.what, accountHealthMaxID).
				WithHint("Give the id as a whole number, such as --%s 3.", healthFlag(f.name))
		}
		ids[f.name] = n
		body[f.name] = n
	}
	if _, ok := ids["ppc_network_id"]; !ok {
		if _, acct := ids["ppc_account_id"]; acct {
			return nil, validationError("--ppc-account-id needs --ppc-network-id, the traffic source the account belongs to").
				WithHint("Find the source with `p202 ppc-account list`, then pass both.")
		}
		for _, w := range append(append([]string{}, reportWindowFlags...), "export_time_zone") {
			if cmd.Flags().Changed(w) {
				return nil, validationError("--%s applies with --ppc-network-id only: the dates Prosper202 reads that traffic source's sales for", healthFlag(w)).
					WithHint("Name the traffic source the export's clicks were sent through with --ppc-network-id, or drop --%s.", healthFlag(w))
			}
		}
	}
	if cmd.Flags().Changed("export_time_zone") {
		zone, _ := cmd.Flags().GetString("export_time_zone")
		if cmd.Flags().Changed("period") {
			return nil, validationError("--export-time-zone applies to dates, not to --period").
				WithHint("Give --time-from and --time-to, or neither to use the export's dates.")
		}
		body["export_time_zone"] = zone
	}
	for _, w := range reportWindowFlags {
		v, _ := cmd.Flags().GetString(w)
		if cmd.Flags().Changed(w) {
			if strings.TrimSpace(v) == "" {
				return nil, validationError("--%s is empty", healthFlag(w)).WithHint("Give a date such as 2026-11-01, or a period such as last30.")
			}
			body[w] = v
		}
	}

	var data []byte
	var err error
	if exportSet {
		if strings.TrimSpace(export) == "" {
			return nil, validationError("--export is empty: give the export's text").
				WithHint("Paste the Google Ads reports as CSV or tab-separated text, or pass --file with the saved export.")
		}
		file, data = "--export", []byte(export)
	} else if file == "-" {
		if isTerminal(os.Stdin) {
			return nil, validationError("--file - reads the export from stdin, and stdin is not a pipe or a file").
				WithHint("Pipe the export in (`cat export.csv | p202 report account-health --file -`), or pass its path.")
		}
		data, err = io.ReadAll(io.LimitReader(os.Stdin, accountHealthMaxBytes+1))
	} else {
		var f *os.File
		if f, err = os.Open(file); err == nil {
			data, err = io.ReadAll(io.LimitReader(f, accountHealthMaxBytes+1))
			_ = f.Close()
		}
	}
	if err != nil {
		return nil, validationError("reading %s: %v", file, err).
			WithHint("Give a readable CSV or tab-separated export, or - to read it from stdin.")
	}
	if len(data) > accountHealthMaxBytes {
		return nil, validationError("%s is over %d bytes", file, accountHealthMaxBytes).
			WithHint("Export a shorter date range, or leave out the reports with the most rows (search terms) and check them separately.")
	}
	if !utf8.Valid(data) {
		return nil, validationError("%s is not UTF-8 text", file).
			WithHint("Save the export as UTF-8: Google Ads offers CSV and TSV downloads in UTF-8, and Excel offers \"CSV UTF-8\".")
	}
	body["export"] = string(data)
	return body, nil
}

// healthFlag is a flag as text shows it: kebab-case.
func healthFlag(name string) string {
	return strings.ReplaceAll(name, "_", "-")
}

var reportAccountHealthCmd = &cobra.Command{
	Use:   "account-health",
	Short: "Check a Google Ads export for waste and setup problems",
	Long: "Reads a Google Ads export (the campaign, keyword, negative keyword, ad and search terms reports,\n" +
		"or one Google Ads Editor export) and runs 55 checks on conversion tracking, budgets and bidding,\n" +
		"campaign settings, match types, search terms and negatives, ads and structure. Each check passes,\n" +
		"needs a review, needs a fix, or could not be checked from what the export holds; the answer\n" +
		"scores the account from 0 to 100 once 8 checks could run, and lists the fixes biggest first.\n\n" +
		"With --ppc-network-id, the traffic source the account's clicks were sent through, the waste\n" +
		"checks judge spend on the sales Prosper202 tracked from that source, not on Google's conversion\n" +
		"count: a keyword takes the sales of Prosper202's keyword of the same text, and a campaign those\n" +
		"of the utm_campaign of the same name, or of its keywords when every one that spent was matched,\n" +
		"each only where Prosper202 saw between half and one and a half times Google's clicks; a matched\n" +
		"row is expected sales on the share of its clicks Prosper202 saw. The other checks keep Google's\n" +
		"count, and one more compares the two counts, the two click totals, and how much of the dates'\n" +
		"sales the source's click-to-sale delay expects in by now.\n" +
		"The dates are the export's own, or --time-from and --time-to (or --period), read in\n" +
		"--export-time-zone (the Google Ads account's zone) or else the Prosper202 account's. Without\n" +
		"--ppc-account-id, the account the export's Account or Customer ID column names is read when it is\n" +
		"one of the source's. tracked in the answer says what was matched; each check's judged_on says\n" +
		"whose count it used.\n\n" +
		"A keyword, search term or campaign that spent with no conversions is flagged only when that is\n" +
		"more than chance at the rate of the others counted the same way (Benjamini-Hochberg, 5% false\n" +
		"discovery rate across the rows tested); its money is its spend less what its sales are still\n" +
		"likely to be worth.\n\n" +
		"Nothing is stored and nothing is changed in Google Ads, and no AI model is asked: the checks are\n" +
		"rules. The command exits 0 whatever was found. Needs a role with access_to_campaign_data; a\n" +
		"read-only key may run it.",
	Example: "  p202 report account-health --file account-export.csv\n" +
		"  p202 report account-health --file export.tsv --ppc-network-id 3 --json\n" +
		"  p202 report account-health --file export.csv --ppc-network-id 3 --time-from 2026-11-01 --time-to 2026-11-30\n" +
		"  p202 report account-health --file export.csv --ppc-network-id 3 --export-time-zone America/Los_Angeles\n" +
		"  pbpaste | p202 report account-health --file -",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		body, err := accountHealthBody(cmd)
		if err != nil {
			return err
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		if err := rejectMultiProfile(cmd); err != nil {
			return err
		}
		data, err := c.Post("reports/account-health", body)
		if err != nil {
			var apiErr *api.APIError
			if errors.As(err, &apiErr) && apiErr.Status == 404 && !c.SupportsCapability("features", "account_health") && c.CapabilitiesError() == nil {
				return withHint(err, "This server has no account health check (capabilities features.account_health): upgrade Prosper202 to 1.9.81 or later.")
			}
			return err
		}
		if jsonOutput || ndjsonOutput || quietOutput {
			return render(data)
		}
		return printAccountHealth(cmd, data)
	},
}

// printAccountHealth prints the score, what the waste was judged on, and the fix list.
func printAccountHealth(cmd *cobra.Command, data []byte) error {
	var check accountHealthCheck
	if err := json.Unmarshal(data, &check); err != nil || check.Data.FixList == nil {
		if err == nil {
			err = errors.New("no fix_list")
		}
		return &CLIError{Category: "server", ExitCode: ExitServer, Cause: err,
			Message: fmt.Sprintf("the server's answer is not an account health check (%v)", err),
			Hint:    "Check the server with `p202 system health`; rerun with --json to see what it sent."}
	}
	d := check.Data
	out := cmd.OutOrStdout()
	if d.Score != nil && d.Grade != nil {
		_, _ = fmt.Fprintf(out, "Score %d/100: %s\n", *d.Score, *d.Grade)
	} else {
		_, _ = fmt.Fprintf(out, "No score: %d checks could run, %d are needed\n", d.Checked, d.MinChecks)
	}
	_, _ = fmt.Fprintf(out, "%d of %d checks ran: %d pass, %d to review, %d to fix; %d need data the export does not hold\n",
		d.Checked, d.Total, d.Pass, d.Review, d.Fix, d.NotChecked)
	if d.Totals.Cost != nil {
		line := fmt.Sprintf("Spend %s %s", d.Totals.Cost.String(), d.Currency)
		if d.Totals.Conversions != nil {
			line += ", " + d.Totals.Conversions.String() + " conversions"
		}
		if d.Totals.CostPerConversion != nil {
			line += ", " + d.Totals.CostPerConversion.String() + " each"
		}
		if d.Totals.From != nil {
			line += " (from the " + strings.ReplaceAll(*d.Totals.From, "_", " ") + ")"
		}
		_, _ = fmt.Fprintln(out, line)
	}
	if t := d.Tracked; t != nil {
		google, used := "?", "?"
		if t.Conversions.Google != nil {
			google = t.Conversions.Google.String()
		}
		if t.Conversions.Used != nil {
			used = t.Conversions.Used.String()
		}
		scope := t.TrafficSource.Name + ", every account"
		if t.PpcAccount != nil {
			scope = t.TrafficSource.Name + " > " + t.PpcAccount.Name
			if t.PpcAccount.From == "export" {
				scope += " (the account the export names)"
			}
		}
		_, _ = fmt.Fprintf(out, "Waste checks judged on the tracked sales of %s: %s conversions in place of Google's %s; keywords %d matched, %d in several places, %d with under half of Google's clicks, %d with over one and a half times them, %d not found; campaigns %d by utm_campaign, %d by keywords, %d not matched\n",
			scope, used, google, t.Keywords.Matched, t.Keywords.InSeveralPlaces, t.Keywords.TooFewClicks, t.Keywords.TooManyClicks, t.Keywords.NotFound,
			t.Campaigns.ByUtm, t.Campaigns.ByKeywords, t.Campaigns.NotMatched)
		if t.Clicks.Prosper202 != nil && t.Clicks.Google != nil {
			zone := t.Window.TimeZone
			if t.Window.TimeZoneFrom == "prosper202" {
				zone += ", Prosper202's zone; pass --export-time-zone if the Google Ads account's differs"
			}
			_, _ = fmt.Fprintf(out, "Clicks over the dates (%s): Prosper202 %s, Google %s\n", zone, t.Clicks.Prosper202.String(), t.Clicks.Google.String())
		}
		if t.Conversions.RevenueCurrencyMatches != nil && !*t.Conversions.RevenueCurrencyMatches {
			_, _ = fmt.Fprintf(out, "Prosper202's revenue is in %s, not %s: conversion value is Google's throughout\n", t.Conversions.RevenueCurrency, d.Currency)
		}
		if t.Window.SalesMayStillArrive {
			share := "Some"
			if t.Window.SalesArrivedShare != nil {
				if f, err := t.Window.SalesArrivedShare.Float64(); err == nil {
					share = fmt.Sprintf("About %.0f%%", f*100)
				}
			}
			basis := "by the source's measured click-to-sale delay"
			switch t.Window.DelayBasis {
			case "preset":
				basis = "by an assumed click-to-sale delay (too few sales measured)"
			case "account":
				basis = "by the click-to-sale delay of all of Prosper202's sales"
			}
			_, _ = fmt.Fprintf(out, "%s of the dates' sales are expected in by now, %s; the rest may still arrive\n", share, basis)
		}
		if t.Keywords.Truncated {
			_, _ = fmt.Fprintln(out, "Prosper202's keyword report had more rows than were read; keywords past them keep Google's count")
		}
	}
	for _, s := range d.Skipped {
		_, _ = fmt.Fprintf(out, "Skipped: %s (%d)\n", s.What, s.Count)
	}
	_, _ = fmt.Fprintf(out, "\n%s\n", strings.TrimRight(*d.FixList, "\n"))
	return nil
}

func init() {
	reportAccountHealthCmd.Flags().String("file", "", "The Google Ads export to check, CSV or tab-separated (- for stdin)")
	reportAccountHealthCmd.Flags().String("export", "", "The export's text itself, in place of --file")
	reportAccountHealthCmd.Flags().String("ppc_network_id", "", "Judge waste on the sales Prosper202 tracked from this traffic source (from `p202 ppc-network list`)")
	reportAccountHealthCmd.Flags().String("ppc_account_id", "", "Only this traffic source account of that source (from `p202 ppc-account list`); needs --ppc-network-id")
	reportAccountHealthCmd.Flags().StringP("period", "p", "", "With --ppc-network-id: the period to read sales for, in place of the export's dates")
	enumFlag(reportAccountHealthCmd, "period", newEnum(reportPeriods))
	reportAccountHealthCmd.Flags().String("time_from", "", "With --ppc-network-id: "+timeFromHelp)
	reportAccountHealthCmd.Flags().String("time_to", "", "With --ppc-network-id: "+timeToHelp)
	reportAccountHealthCmd.Flags().String("export_time_zone", "", "With --ppc-network-id: the Google Ads account's time zone (America/New_York); the export's dates are read in it")
	reportCmd.AddCommand(reportAccountHealthCmd)
}
