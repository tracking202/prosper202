package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"regexp"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// Location bid changes from the geo report, written to a Google Ads campaign
// through a connected destination. Applying takes the plan a preview
// answered, so what is written is what was shown.

var (
	googleAdsCampaignIDPattern = regexp.MustCompile(`^[1-9][0-9]{0,18}$`)
	geoBidPlanPattern          = regexp.MustCompile(`^[0-9a-f]{16}$`)
)

var destinationCampaignsCmd = &cobra.Command{
	Use:   "campaigns <id>",
	Short: "Google Ads campaigns a connected destination can change",
	Long: "Reads, from Google, the campaigns of the destination's account: each with its ID, name, status, type\n" +
		"and bidding, and a note when location bid changes would not be made to it (smart bidding takes\n" +
		"exclusions only). `p202 destination geo-bids <id> --campaign <ID> --dry-run` previews the changes.",
	Args: cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := destinationArg(args[0]); err != nil {
			return err
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("destinations/"+args[0]+"/google-ads/campaigns", nil)
		var apiErr *api.APIError
		if errors.As(err, &apiErr) && apiErr.Status == http.StatusNotFound && !c.SupportsCapability("features", "google_ads_geo_bids") && c.CapabilitiesError() == nil {
			return withHint(err, "%s", geoBidsUpgradeHint)
		}
		if err != nil {
			return googleAdsReadError(err, fmt.Sprintf("The destination must be a connected Google Ads one with an account picked: `p202 destination get %s` shows its status, `p202 destination pick %s --account <name or ID>` picks one.", args[0], args[0]))
		}
		return render(data)
	},
}

var destinationGeoBidsCmd = &cobra.Command{
	Use:   "geo-bids <id>",
	Short: "Write geo report bid changes to a Google Ads campaign",
	Long: "Judges each location as `p202 report geo` does, over the same window and filters, and writes the\n" +
		"bid changes to one campaign of the destination's Google Ads account as one change: a bid change on a\n" +
		"location the campaign targets, a new location with its bid, or an exclusion. Targeting is never\n" +
		"widened, and smart bidding campaigns get exclusions only.\n\n" +
		"Preview first: --dry-run changes nothing, asks Google whether it would take the changes, and answers\n" +
		"a plan. Applying takes that plan, and is refused if the campaign or the figures moved since.\n\n" +
		"  p202 destination geo-bids 2 --campaign 9001 --ppc-account-id 3 --period last30 --dry-run\n" +
		"  p202 destination geo-bids 2 --campaign 9001 --ppc-account-id 3 --period last30 --plan 1f0c9a2b7d3e4f50",
	Args: cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := destinationArg(args[0]); err != nil {
			return err
		}
		campaign, _ := cmd.Flags().GetString("campaign")
		if !googleAdsCampaignIDPattern.MatchString(campaign) {
			return validationError("--campaign must be a Google Ads campaign ID, a whole number: %q", campaign).
				WithHint("`p202 destination campaigns %s` lists the campaigns and their IDs.", args[0])
		}
		dryRun, _ := cmd.Flags().GetBool("dry-run")
		plan, _ := cmd.Flags().GetString("plan")
		if cmd.Flags().Changed("plan") && !geoBidPlanPattern.MatchString(plan) {
			return validationError("--plan must be the 16-character plan a preview answered: %q", plan).
				WithHint("Run the same command with --dry-run and copy its plan.")
		}
		if plan == "" && !dryRun {
			return validationError("applying needs --plan: the plan of a preview, so what is written is what you saw").
				WithHint("Run the same command with --dry-run first, read the changes, then run it again with --plan <the plan it printed>.")
		}
		if api.StagedMode() {
			return validationError("--staged cannot apply to `destination geo-bids`: the route is not stageable").
				WithHint("Run it without --staged; --dry-run previews.")
		}
		report, err := geoParams(cmd)
		if err != nil {
			return err
		}
		allSources, _ := cmd.Flags().GetBool("all-traffic-sources")
		if !allSources && report["ppc_account_id"] == "" && report["ppc_network_id"] == "" {
			return validationError("name the traffic source whose clicks Google Ads sends: --ppc-account-id or --ppc-network-id").
				WithHint("`p202 ppc-account list` shows the ids; --all-traffic-sources judges on every source's clicks instead.")
		}
		body := map[string]interface{}{"campaign_id": campaign, "report": report}
		if allSources {
			body["all_traffic_sources"] = true
		}
		if plan != "" {
			body["plan"] = plan
		}
		var params map[string]string
		if dryRun {
			params = map[string]string{"dry_run": "1"}
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.PostUpdate("destinations/"+args[0]+"/google-ads/geo-bids", params, body)
		if err != nil {
			return geoBidsError(c, err, args[0])
		}
		if err := render(data); err != nil {
			return err
		}
		noteForPeople(cmd, geoBidsNote(data))
		return nil
	},
}

// geoBidsUpgradeHint is the 404 of a server from before these routes.
const geoBidsUpgradeHint = "This server cannot write to Google Ads campaigns (capabilities features.google_ads_geo_bids): upgrade Prosper202 to 1.9.81 or later. `p202 report geo --export google-ads` prints the changes to paste."

// geoBidsError names the next step for the answers a person acts on.
func geoBidsError(c *api.Client, err error, id string) error {
	var apiErr *api.APIError
	if !errors.As(err, &apiErr) {
		return err
	}
	if apiErr.Status == http.StatusNotFound && !c.SupportsCapability("features", "google_ads_geo_bids") && c.CapabilitiesError() == nil {
		return withHint(err, "%s", geoBidsUpgradeHint)
	}
	switch refusalStatus(apiErr) {
	case http.StatusConflict:
		details, _ := apiErr.Raw["details"].(map[string]interface{})
		switch details["reason"] {
		case "campaign_busy":
			return withHint(err, "Another Google Ads request is running for this campaign. Retry with --dry-run after it completes.")
		case "pending_verification":
			return withHint(err, "Use --dry-run to check the previous attempt. Wait for verification_pending to clear before applying any new plan.")
		}
		return withHint(err, "The campaign or the figures moved since the preview: run it again with --dry-run and apply the plan it prints. --time-from and --time-to fix the window, so the figures stop moving.")
	case http.StatusNotFound:
		return withHint(err, "%s", destinationListHint)
	case http.StatusBadGateway:
		details, _ := apiErr.Raw["details"].(map[string]interface{})
		if reason, _ := details["reason"].(string); reason == "unconfirmed" {
			return withHint(err, "The changes may have been made: do not apply again until --dry-run confirms the earlier attempt and verification_pending clears.")
		}
	case http.StatusUnprocessableEntity:
		if _, ok := apiErr.FieldErrors["campaign_id"]; ok {
			return withHint(err, "`p202 destination campaigns %s` lists the campaigns and which take location bid changes.", id)
		}
		if _, ok := apiErr.FieldErrors["google_ads"]; ok {
			return withHint(err, "That is Google's answer, and nothing in the campaign was changed. `p202 destination get %s` shows the destination's status; `p202 destination connect %s` connects it again when Google refused its sign-in.", id, id)
		}
	}
	return err
}

// geoBidsNote says what happened and what to run next.
func geoBidsNote(data []byte) string {
	var resp struct {
		Data struct {
			VerificationPending bool              `json:"verification_pending"`
			DryRun              bool              `json:"dry_run"`
			Changes             []json.RawMessage `json:"changes"`
			Plan                string            `json:"plan"`
			PlanMatches         *bool             `json:"plan_matches"`
			GoogleCheck         *struct {
				Accepted *bool `json:"accepted"`
			} `json:"google_check"`
			Applied []json.RawMessage `json:"applied"`
		} `json:"data"`
	}
	if json.Unmarshal(data, &resp) != nil {
		return ""
	}
	d := resp.Data
	if d.VerificationPending {
		return "Google Ads has not confirmed the earlier attempt. Run the same command with --dry-run to check it again."
	}
	if len(d.Changes) == 0 {
		return "There are no new changes to apply. See left_alone for details."
	}
	if !d.DryRun {
		return fmt.Sprintf("Applied %d changes; Google Ads shows each of them.", len(d.Applied))
	}
	if d.GoogleCheck != nil && d.GoogleCheck.Accepted != nil && !*d.GoogleCheck.Accepted {
		return "Google Ads would refuse these changes. Correct the issue in google_check and run a new --dry-run."
	}
	note := fmt.Sprintf("Nothing was changed. To apply these %d changes, run the same command without --dry-run and with --plan %s.", len(d.Changes), d.Plan)
	if d.PlanMatches != nil && !*d.PlanMatches {
		note = "The plan you passed no longer matches: the campaign or the figures moved. " + note
	}
	if d.GoogleCheck != nil && d.GoogleCheck.Accepted == nil {
		note += " Google Ads could not check them just now."
	}
	return canonicalFlags(note)
}

func init() {
	addReportFilters(destinationGeoBidsCmd)
	destinationGeoBidsCmd.Flags().String("campaign", "", "The Google Ads campaign ID (from `p202 destination campaigns`)")
	destinationGeoBidsCmd.Flags().String("level", "country", "Which locations to judge: {values}")
	enumFlag(destinationGeoBidsCmd, "level", newEnum(geoLevels, enumFoldCase()))
	destinationGeoBidsCmd.Flags().String("metric", "cpa", "What to judge: {values}")
	enumFlag(destinationGeoBidsCmd, "metric", newEnum(geoMetrics, enumFoldCase()))
	destinationGeoBidsCmd.Flags().String("target", "", "The cost per sale (cpa) or return (roas) to beat; the account's own when left out")
	destinationGeoBidsCmd.Flags().String("max-increase", "", "The largest bid increase, in percent, 10 to 300 (default 50)")
	destinationGeoBidsCmd.Flags().Bool("all-traffic-sources", false, "Judge on every traffic source's clicks, not only one source's")
	destinationGeoBidsCmd.Flags().Bool("dry-run", false, "Preview: change nothing, and print the plan to apply")
	destinationGeoBidsCmd.Flags().String("plan", "", "Apply: the plan a --dry-run printed")
	destinationCmd.AddCommand(destinationCampaignsCmd, destinationGeoBidsCmd)
}
