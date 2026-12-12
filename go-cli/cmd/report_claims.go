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

// claimFlags are the claim lists, flag to request parameter: PlatformClaimsController's own parameters.
var claimFlags = []struct{ flag, param, what string }{
	{"claimed-conversions", "claimed_conversions", "conversions each platform claims"},
	{"claimed-revenue", "claimed_revenue", "revenue each platform claims"},
	{"claimed-view-through", "claimed_view_through", "part of each claim the platform credits to ad views"},
}

// claimEntryPattern is one ID:NUMBER entry as PlatformClaimsController::claimList() reads it.
var claimEntryPattern = regexp.MustCompile(`^([1-9][0-9]{0,9}):([0-9]{1,13}(?:\.[0-9]{1,4})?)$`)

// claimsMaxSources is PlatformClaimsController::MAX_SOURCES.
const claimsMaxSources = 20

// claimsMaxValue is PlatformClaimsController::MAX_VALUE, the largest figure one source may claim.
const claimsMaxValue = 1e12

// claimsTableFields are the columns a table shows: the claim, Prosper202's count, and what they say together.
var claimsTableFields = []string{"ppc_network_id", "name", "platform", "counted_conversions", "tracked_conversions",
	"over_claim", "extra_conversions", "likely_share", "cpa_claimed", "cpa_tracked", "roas_claimed", "roas_tracked"}

var reportClaimsCmd = &cobra.Command{
	Use:   "claims",
	Short: "What each ad platform claims it drove, beside the sales Prosper202 counted from that traffic source",
	Long: "Puts the conversions (and revenue) each ad platform reports beside what Prosper202 counted for the traffic\n" +
		"source that platform sends, over the same window and filters, and how far the claims add up past the sales\n" +
		"Prosper202 counted: over_claim is the claim divided by Prosper202's count, extra_conversions the difference.\n" +
		"Each purchase counts, as the platforms count purchases (a click that bought twice is two, and a refunded\n" +
		"sale stays counted); --counting one counts each click that bought once, for a platform set to count one\n" +
		"conversion per click. Claimed revenue is compared with Prosper202's revenue before refunds.\n" +
		"likely_share is what the claims alone suggest each platform drove when the sales they both claim are split\n" +
		"evenly, with likely_share_low and likely_share_high the bounds.\n\n" +
		"Give each claim against its traffic source id (from `p202 ppc-network list`) as ID:NUMBER pairs:\n" +
		"--claimed-conversions 3:480,5:260. --claimed-revenue and --claimed-view-through take the same form for\n" +
		"sources that are claimed; --click-only takes each claim's view-through (and the same share of its revenue)\n" +
		"out before comparing. Nothing is read from or sent to any ad platform.",
	Example: "  p202 report claims --claimed-conversions 3:480,5:260 --period last30\n" +
		"  p202 report claims --claimed-conversions 3:480 --claimed-revenue 3:24000 --claimed-view-through 3:120 --click-only",
	RunE: func(cmd *cobra.Command, args []string) error {
		params, err := claimsParams(cmd)
		if err != nil {
			return err
		}
		client, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		if err := rejectMultiProfile(cmd); err != nil {
			return err
		}
		data, err := client.Get("reports/claims", params)
		if err != nil {
			return claimsRequestError(client, err)
		}
		if jsonOutput || ndjsonOutput {
			return render(data)
		}
		var answer claimsAnswer
		if err := json.Unmarshal(data, &answer); err != nil || answer.Totals == nil {
			if err == nil {
				err = errors.New("no totals")
			}
			return &CLIError{Category: "server", ExitCode: ExitServer, Cause: err,
				Message: fmt.Sprintf("the claims report could not be read (%v)", err),
				Hint:    "The server answered something other than a claims report. Check it with `p202 system health`, or read the answer with --json."}
		}
		table := data
		if !wideOutput && strings.TrimSpace(fieldsFlag) == "" {
			if table, err = claimsTableRows(data); err != nil {
				return err
			}
		}
		if err := render(table); err != nil {
			return err
		}
		noteForPeople(cmd, claimsSummaryNote(*answer.Totals, answer.ClickOnly))
		return nil
	},
}

// claimsParams reads the window, the filters and the claims into the request, refusing what the server would refuse
// before any request is made.
func claimsParams(cmd *cobra.Command) (map[string]string, error) {
	if cmd.Flags().Changed("ppc-network-id") {
		return nil, validationError("--ppc-network-id is not a filter of this report: the claims name the traffic sources, and the other sources are what the claims are compared with").
			WithHint("Name each source in --claimed-conversions (ID:NUMBER pairs); ids are from `p202 ppc-network list`.")
	}
	params := collectReportParams(cmd)
	// A configured report default for the traffic source filters the other reports; here the claims name the sources.
	delete(params, "ppc_network_id")
	lists := map[string]map[string]string{}
	for _, f := range claimFlags {
		raw, _ := cmd.Flags().GetString(f.flag)
		if strings.TrimSpace(raw) == "" {
			if f.flag == "claimed-conversions" {
				return nil, validationError("--claimed-conversions is required: the %s, as ID:NUMBER pairs against the traffic source each sends (3:480,5:260)", f.what).
					WithHint("Find the traffic source ids with `p202 ppc-network list`, then pass --claimed-conversions 3:480,5:260.")
			}
			continue
		}
		seen := map[string]string{}
		var entries []string
		for _, entry := range strings.Split(raw, ",") {
			entry = strings.TrimSpace(entry)
			m := claimEntryPattern.FindStringSubmatch(entry)
			if m == nil {
				return nil, validationError("invalid --%s entry %q: ID:NUMBER, a traffic source id, a colon, and a number of 0 or more with up to 4 decimals", f.flag, entry).
					WithHint("Write each claim as 3:480 or 3:1250.5, separated by commas, with no currency sign or thousands separators.")
			}
			if v, err := strconv.ParseFloat(m[2], 64); err != nil || v > claimsMaxValue {
				return nil, validationError("invalid --%s entry %q: %s is above 1000000000000", f.flag, entry, m[2]).
					WithHint("Each claim is at most 1000000000000; check the figure was copied without extra digits.")
			}
			if _, dup := seen[m[1]]; dup {
				return nil, validationError("invalid --%s: traffic source %s is named twice", f.flag, m[1]).
					WithHint("Give each traffic source once per list.")
			}
			seen[m[1]] = m[2]
			entries = append(entries, entry)
		}
		if len(seen) > claimsMaxSources {
			return nil, validationError("invalid --%s: %d traffic sources, at most %d in one check", f.flag, len(seen), claimsMaxSources).
				WithHint("Split the sources over two runs; each run compares its claims with the account's total.")
		}
		lists[f.flag] = seen
		params[f.param] = strings.Join(entries, ",")
	}
	for _, flag := range []string{"claimed-revenue", "claimed-view-through"} {
		for id := range lists[flag] {
			if _, ok := lists["claimed-conversions"][id]; !ok {
				return nil, validationError("--%s names traffic source %s, which --claimed-conversions does not", flag, id).
					WithHint("Every source claimed takes its conversions in --claimed-conversions.")
			}
		}
	}
	for id, view := range lists["claimed-view-through"] {
		v, _ := strconv.ParseFloat(view, 64)
		c, _ := strconv.ParseFloat(lists["claimed-conversions"][id], 64)
		if v > c {
			return nil, validationError("--claimed-view-through for traffic source %s (%s) is more than its claimed conversions (%s)", id, view, lists["claimed-conversions"][id]).
				WithHint("View-through is the part of a platform's conversions it credits to ad views, so it is at most that source's --claimed-conversions.")
		}
	}
	clickOnly, _ := cmd.Flags().GetBool("click-only")
	if clickOnly {
		var missing []string
		for id := range lists["claimed-conversions"] {
			if _, ok := lists["claimed-view-through"][id]; !ok {
				missing = append(missing, id)
			}
		}
		if len(missing) > 0 {
			sort.Strings(missing)
			return nil, validationError("--click-only takes view-through out of every claim; missing --claimed-view-through for sources %s", strings.Join(missing, ", ")).
				WithHint("Pass the view-through count for each claim. Enter ID:0 if a source reports none, or omit --click-only.")
		}
		params["click_only"] = "1"
	}
	counting, _ := cmd.Flags().GetString("counting")
	switch counting {
	case "every", "one":
		params["counting"] = counting
	default:
		return nil, validationError("invalid --counting %q: every (each purchase, as the platforms count purchases) or one (each click that bought, once)", counting).
			WithHint("Match the platform's conversion counting setting: --counting every for purchases, --counting one for leads counted once per click.")
	}
	return params, nil
}

// claimsRequestError names the upgrade when the server has no claims report.
func claimsRequestError(c *api.Client, err error) error {
	var apiErr *api.APIError
	if errors.As(err, &apiErr) && apiErr.Status == 404 && !c.SupportsCapability("features", "report_claims") && c.CapabilitiesError() == nil {
		return withHint(err, "This server has no claims report (capabilities features.report_claims): upgrade Prosper202 to 1.9.81 or later. `p202 report breakdown --breakdown ppc_network` lists each source's own conversions.")
	}
	return err
}

// claimsTotals is the part of GET /reports/claims's totals the note reads.
type claimsTotals struct {
	Conversions      json.Number  `json:"conversions"`
	ClaimedSources   json.Number  `json:"claimed_sources_conversions"`
	OtherConversions json.Number  `json:"other_conversions"`
	Claimed          json.Number  `json:"claimed"`
	Extra            json.Number  `json:"extra_conversions"`
	OverClaim        *json.Number `json:"over_claim"`
	Verdict          *string      `json:"verdict"`
}

type claimsAnswer struct {
	Totals    *claimsTotals `json:"totals"`
	ClickOnly bool          `json:"click_only"`
}

// claimsTableRows keeps a table to the columns that compare a claim; --wide or --fields shows the rest.
func claimsTableRows(data []byte) ([]byte, error) {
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
		out := make(map[string]interface{}, len(claimsTableFields))
		for _, f := range claimsTableFields {
			out[f] = row[f]
		}
		trimmed = append(trimmed, out)
	}
	answer["data"] = trimmed
	return json.Marshal(answer)
}

// claimsSummaryNote is the line under the table: the claims against Prosper202's count, in one sentence.
func claimsSummaryNote(t claimsTotals, clickOnly bool) string {
	claimed := "The platforms claim " + t.Claimed.String()
	if clickOnly {
		claimed += " (clicks only)"
	}
	counted := fmt.Sprintf("Prosper202 counted %s from those sources (%s from sources not claimed, %s in all)",
		t.ClaimedSources, t.OtherConversions, t.Conversions)
	verdict := ""
	if t.Verdict != nil {
		verdict = *t.Verdict
	}
	switch verdict {
	case "over":
		if t.ClaimedSources.String() == "0" {
			return claimed + "; " + counted + ": none from the claimed sources, so check that their conversions reach Prosper202."
		}
		return fmt.Sprintf("%s; %s: %sx, %s more than Prosper202 counted.", claimed, counted, t.OverClaim, t.Extra)
	case "under":
		return fmt.Sprintf("%s; %s: fewer than counted, so a platform may not see every sale.", claimed, counted)
	case "matches":
		return fmt.Sprintf("%s; %s: about the same.", claimed, counted)
	}
	return claimed + "; Prosper202 counted no sales in this window, so there is nothing to compare them with."
}

func init() {
	addReportFilters(reportClaimsCmd)
	// The claims name the sources; the flag is refused, and hidden so no help offers it.
	_ = reportClaimsCmd.Flags().MarkHidden("ppc_network_id")
	for _, f := range claimFlags {
		reportClaimsCmd.Flags().String(f.flag, "", "The "+f.what+", as ID:NUMBER pairs: traffic source id and figure (3:480,5:260)")
	}
	reportClaimsCmd.Flags().String("counting", "every", "How the platforms count: every purchase, or one per click that bought")
	reportClaimsCmd.Flags().Bool("click-only", false, "Take each claim's view-through (and the same share of its revenue) out before comparing")
	reportCmd.AddCommand(reportClaimsCmd)
}
