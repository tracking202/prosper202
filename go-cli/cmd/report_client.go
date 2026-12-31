package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"regexp"
	"strings"
	"unicode/utf8"

	"github.com/spf13/cobra"

	"p202/internal/api"
)

// clientReportGoals are ClientReport::GOALS.
var clientReportGoals = []string{"cpa", "roas"}

// clientReportTarget is ClientReportOptions' target: a plain number above 0.
var clientReportTarget = regexp.MustCompile(`^[0-9]{1,12}(\.[0-9]{1,6})?$`)

// clientReportNameMax is ClientReportOptions::NAME_MAX, in characters.
const clientReportNameMax = 100

var reportClientCmd = &cobra.Command{
	Use:   "client",
	Short: "A date range written up for a client: what happened, why, what next",
	Long: "The Client Report page: a window written up in plain sentences against the window\n" +
		"before it. A headline, what happened and why (conversion rate, click price, order value),\n" +
		"the campaigns that drove it, what is worth knowing (days with spend and no conversions,\n" +
		"a weaker second half), the key figures and up to three next steps. A change too small\n" +
		"for the traffic behind it is marked as one that could be chance. A campaign is called\n" +
		"better or worse than the rest only when a gap that wide would turn up by chance less\n" +
		"than 1 time in 20 across all the campaigns compared.\n\n" +
		"A recent window whose late sales are still to come is read at what it is expected to\n" +
		"reach and marked not final, and nothing that rests on conversions is called until 95%\n" +
		"of its sales are in (the account's own delay from click to sale, as report late-sales\n" +
		"measures it).\n\n" +
		"With no window it covers last month, whole: --period (lastmonth, last30, ...) or\n" +
		"--time-from and --time-to choose another. --show real leaves filtered clicks out, as\n" +
		"the Overview does under Show: real; the report says which it counted. It reads totals\n" +
		"only: no visitor or customer details.\n\n" +
		"Prints the report as text to paste into an email; --html prints it as a standalone HTML\n" +
		"document to save, send or print to PDF; --json answers the figures behind it as well.\n\n" +
		"  p202 report client --client \"Acme\" --prepared-by \"Sam\"\n" +
		"  p202 report client --period last30 --goal cpa --target 25 --conversion-word lead\n" +
		"  p202 report client --time-from 2026-11-01 --time-to 2026-11-30 --html > november.html",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		params := collectReportParams(cmd)
		if params["period"] == "" && (params["time_from"] == "") != (params["time_to"] == "") {
			return validationError("a client report needs a window with both ends: --time-from and --time-to together").
				WithHint("For example --time-from 2026-11-01 --time-to 2026-11-30, or --period last30; with no window it covers last month.")
		}
		if show := params["show"]; show != "" && show != "all" && show != "real" {
			return validationError("--show %s is not a count a client report can state: all or real", show).
				WithHint("--show real leaves filtered clicks out, as the Overview does under Show: real; --show all counts every click.")
		}
		if params["period"] == "alltime" {
			return validationError("--period alltime has no period before it to compare with").
				WithHint("Choose a window with a start, such as --period lastyear or --period last90.")
		}
		goal := enumValue(cmd, "goal")
		target, _ := cmd.Flags().GetString("target")
		target = strings.TrimSpace(target)
		if target != "" {
			if !clientReportTarget.MatchString(target) || strings.Trim(target, "0.") == "" {
				return validationError("--target %q is not a number above 0", target).
					WithHint("Give the number alone, with no currency sign: --target 25 for a cost per conversion, --target 2.5 for a return.")
			}
			if goal == "" {
				return validationError("--target needs --goal, the unit it is in").
					WithHint("--goal cpa --target 25 (money per conversion), or --goal roas --target 2.5 (return on ad spend).")
			}
		}
		for _, f := range []string{"client", "prepared-by"} {
			v, _ := cmd.Flags().GetString(f)
			if utf8.RuneCountInString(strings.TrimSpace(v)) > clientReportNameMax {
				return validationError("--%s is longer than %d characters", f, clientReportNameMax)
			}
		}
		if err := rejectMultiProfile(cmd); err != nil {
			return err
		}

		if goal != "" {
			params["goal"] = goal
		}
		if target != "" {
			params["target"] = target
		}
		for flag, param := range map[string]string{"client": "client", "prepared-by": "prepared_by", "conversion-word": "conversion_word"} {
			if v, _ := cmd.Flags().GetString(flag); strings.TrimSpace(v) != "" {
				params[param] = v
			}
		}
		html, _ := cmd.Flags().GetBool("html")
		if html {
			params["html"] = "1"
		}

		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("reports/client", params)
		if err != nil {
			var apiErr *api.APIError
			if errors.As(err, &apiErr) && apiErr.Status == 404 && !c.SupportsCapability("features", "report_client") {
				return withHint(err, "This server has no GET /reports/client; upgrade it to use the Client Report.")
			}
			return err
		}
		// --html names the format itself; only --json or --ndjson typed with it,
		// not one implied by P202_OUTPUT, config or an agent, answers JSON.
		if (jsonOutput || ndjsonOutput) && (!html || !outputImplicit) {
			return render(data)
		}
		var resp struct {
			Text string `json:"text"`
			HTML string `json:"html"`
		}
		if err := json.Unmarshal(data, &resp); err != nil {
			return fmt.Errorf("parsing the client report: %w", err)
		}
		out, part := resp.Text, "text"
		if html {
			out, part = resp.HTML, "html"
		}
		if out == "" {
			return &CLIError{Category: "server", ExitCode: ExitServer,
				Message: "the server answered the client report without its " + part,
				Hint:    "Run it again with --json to see the answer as sent."}
		}
		fmt.Fprint(cmd.OutOrStdout(), out)
		return nil
	},
}

func init() {
	reportClientCmd.Flags().String("goal", "", "What the report judges by: {values} (default: roas when revenue is over a fifth of spend, else cpa)")
	enumFlag(reportClientCmd, "goal", newEnum(clientReportGoals, enumFoldCase()))
	reportClientCmd.Flags().String("target", "", "The goal's target, in its unit: money per conversion for cpa (25), a multiple for roas (2.5); needs --goal")
	reportClientCmd.Flags().String("client", "", "The client's name, printed in the title")
	reportClientCmd.Flags().String("prepared-by", "", "Who prepared it, printed under the title")
	reportClientCmd.Flags().String("conversion-word", "", "What a conversion is called in the report: lead, sale, trial (default conversion)")
	reportClientCmd.Flags().Bool("html", false, "Print the report as a standalone HTML document instead of text")
	addReportFilters(reportClientCmd)
	reportCmd.AddCommand(reportClientCmd)
}
