package cmd

import (
	"fmt"
	"strings"

	"github.com/spf13/cobra"

	"p202/internal/api"
)

// campaignOverviewSorts are the fields GET /campaigns/overview sorts by: the
// campaign list's own (CampaignsController::listSortFields()) and every
// report figure.
var campaignOverviewSorts = append([]string{"aff_campaign_id", "aff_campaign_name", "aff_campaign_payout", "aff_network_id"}, breakdownSorts...)

var campaignOverviewCmd = &cobra.Command{
	Use:   "overview",
	Short: "Every campaign with its clicks, leads, revenue, cost, profit and ROI for a period",
	Long: "One row per campaign, the ones with no clicks in the period included (all 0), which\n" +
		"`report breakdown --breakdown campaign` leaves out. The figures are the breakdown's.\n" +
		"The period defaults to last30. Removed campaigns are not listed. Needs read scope on\n" +
		"campaigns and reports.",
	Example: "  p202 campaign overview --period last7 --sort total_net\n" +
		"  p202 campaign overview --search spring --show real --json\n" +
		"  p202 campaign overview --time-from 2026-10-01 --time-to 2026-10-31 --aff-network-id 3",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		params := map[string]string{}
		for _, f := range append(append([]string{}, reportWindowFlags...), "show") {
			if v := getStringFlagOrDefault(cmd, "report", f); v != "" {
				params[f] = v
			}
		}
		if params["period"] == "" && params["time_from"] == "" && params["time_to"] == "" {
			params["period"] = "last30"
		}
		if v, _ := cmd.Flags().GetString("search"); v != "" {
			params["q"] = v
		}
		if v, _ := cmd.Flags().GetString("aff_network_id"); v != "" {
			params["filter[aff_network_id]"] = v
		}
		if sort := enumValue(cmd, "sort"); sort != "" {
			params["sort"] = sort
			params["sort_dir"] = "DESC"
			if strings.HasPrefix(sort, "aff_") {
				params["sort_dir"] = "ASC"
			}
		}
		if dir := enumValue(cmd, "sort_dir"); dir != "" {
			if params["sort"] == "" {
				return validationError("--sort-dir needs --sort, the field to sort by").
					WithHint("Name one with --sort, e.g. --sort total_net --sort-dir %s.", dir)
			}
			params["sort_dir"] = dir
		}
		for _, page := range []struct {
			flag     string
			min, max int
		}{{"limit", 1, 500}, {"offset", 0, 1 << 30}} {
			if !cmd.Flags().Changed(page.flag) {
				continue
			}
			n, _ := cmd.Flags().GetInt(page.flag)
			if n < page.min || n > page.max {
				return validationError("invalid --%s %d; a whole number from %d to %d", page.flag, n, page.min, page.max)
			}
			params[page.flag] = fmt.Sprint(n)
		}

		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("campaigns/overview", params)
		if isNotFoundErr(err) {
			return withHint(err, "This server has no campaign overview: it came in Prosper202 1.9.82. `p202 campaign list --with-stats` joins the list and the breakdown on an older one.")
		}
		if err != nil {
			return err
		}
		return render(data)
	},
}

func init() {
	f := campaignOverviewCmd.Flags()
	f.StringP("period", "p", "", "Period (default last30): {values}")
	enumFlag(campaignOverviewCmd, "period", newEnum(reportPeriods))
	f.String("time_from", "", timeFromHelp)
	f.String("time_to", "", timeToHelp)
	f.String("show", "", "Which clicks count (default all): {values}")
	enumFlag(campaignOverviewCmd, "show", newEnum(reportShowValues))
	f.String("search", "", "Only campaigns whose name contains this text (case-insensitive)")
	f.String("aff_network_id", "", withIDSource("aff_network_id", "Only campaigns in this category, or several: 1,4"))
	f.StringP("sort", "s", "", "Sort by; figures highest first, the campaign's own fields lowest first")
	enumFlag(campaignOverviewCmd, "sort", metricEnum(campaignOverviewSorts))
	f.String("sort_dir", "", "Sort direction")
	enumFlag(campaignOverviewCmd, "sort_dir", sortDirEnum())
	f.IntP("limit", "l", 50, "Campaigns per page, 1 to 500")
	f.IntP("offset", "o", 0, "Campaigns to skip")
}
