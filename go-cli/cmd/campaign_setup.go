package cmd

import (
	"strings"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// campaignSetupPart is one part of POST /campaigns/setup: the id of one there
// is, or the fields of a new one, by flag.
type campaignSetupPart struct {
	key    string
	idFlag string
	list   string
	fields []string
}

var campaignSetupParts = []campaignSetupPart{
	{"aff_network", "aff-network-id", "p202 aff-network list", []string{"aff-network-name"}},
	{"ppc_account", "ppc-account-id", "p202 ppc-account list", []string{"ppc-account-name", "ppc-network-id"}},
	{"campaign", "aff-campaign-id", "p202 campaign list", []string{"aff-campaign-name", "aff-campaign-url", "aff-campaign-payout"}},
	{"landing_page", "landing-page-id", "p202 landing-page list", []string{"landing-page-nickname", "landing-page-url"}},
	{"tracker", "", "", []string{"click-cpc", "click-cpa"}},
}

func newCampaignSetupCmd() *cobra.Command {
	cmd := &cobra.Command{
		Use:   "setup",
		Short: "Create a campaign and its tracking link in one step",
		Long: "Takes a category, a traffic source account, a campaign and a landing page, each by the id of\n" +
			"one there is or by a new one's fields, and answers the tracking link that joins them. It is\n" +
			"all created or none of it is. Only the campaign is required; a new one needs its category,\n" +
			"and a new account its traffic source (--ppc-network-id).",
		Example: "  p202 campaign setup --aff-network-id 3 --aff-campaign-name \"Offer\" --aff-campaign-url \"https://offer.example/?s=[[subid]]\" --aff-campaign-payout 12 --ppc-account-id 7 --click-cpc 0.25 --dry-run\n" +
			"  p202 campaign setup --aff-campaign-id 42 --landing-page-nickname \"Page B\" --landing-page-url https://lp.example/b",
		Args: cobra.NoArgs,
		RunE: func(cmd *cobra.Command, _ []string) error {
			body, err := campaignSetupBody(cmd)
			if err != nil {
				return err
			}
			c, err := api.NewFromConfig()
			if err != nil {
				return err
			}
			var data []byte
			if dryRun, _ := cmd.Flags().GetBool("dry-run"); dryRun {
				data, err = c.PostDryRun("campaigns/setup", body)
			} else {
				idemKey, _ := cmd.Flags().GetString("idempotency-key")
				data, err = c.PostIdempotent("campaigns/setup", body, idemKey)
			}
			if isNotFoundErr(err) {
				return withHint(err, "This server has no campaign setup: it came in Prosper202 1.9.82. Upgrade it, or make the parts in order with `p202 aff-network create`, `p202 ppc-account create`, `p202 campaign create`, `p202 landing-page create` and `p202 tracker create-with-url`.")
			}
			if err != nil {
				return err
			}
			return render(data)
		},
	}
	f := cmd.Flags()
	f.String("aff-network-id", "", "Category id")
	f.String("aff-network-name", "", "New category's name")
	f.String("ppc-account-id", "", "Traffic source account id")
	f.String("ppc-account-name", "", "New account's name")
	f.String("ppc-network-id", "", "New account's traffic source id")
	f.String("aff-campaign-id", "", "Campaign id")
	f.String("aff-campaign-name", "", "New campaign's name")
	f.String("aff-campaign-url", "", "New campaign's offer URL")
	f.String("aff-campaign-payout", "", "New campaign's payout")
	f.String("landing-page-id", "", "Landing page id, one of the campaign's")
	f.String("landing-page-nickname", "", "New landing page's name")
	f.String("landing-page-url", "", "New landing page's URL")
	f.String("click-cpc", "", "Cost per click")
	f.String("click-cpa", "", "Cost per action, instead of a cost per click")
	f.Bool("dry-run", false, "Show what would be created, create nothing")
	registerIdempotencyKeyFlag(cmd)
	return cmd
}

// campaignSetupBody is the request's body. The server checks the fields and
// how the parts go together; here a part is one id or one new record.
func campaignSetupBody(cmd *cobra.Command) (map[string]interface{}, error) {
	body := map[string]interface{}{}
	for _, part := range campaignSetupParts {
		fields := map[string]interface{}{}
		var given []string
		for _, flag := range part.fields {
			if !cmd.Flags().Changed(flag) {
				continue
			}
			value, _ := cmd.Flags().GetString(flag)
			fields[strings.ReplaceAll(flag, "-", "_")] = value
			given = append(given, "--"+flag)
		}
		if part.idFlag != "" && cmd.Flags().Changed(part.idFlag) {
			if len(given) > 0 {
				return nil, validationError("--%s names one there is and %s describes a new one: send one or the other", part.idFlag, strings.Join(given, ", ")).
					WithHint("`%s` shows the ids there are.", part.list)
			}
			value, _ := cmd.Flags().GetString(part.idFlag)
			id, err := validateID(value)
			if err != nil {
				return nil, withHint(err, "--%s takes an id: `%s` shows them.", part.idFlag, part.list)
			}
			body[part.key] = id
			continue
		}
		if len(fields) > 0 {
			body[part.key] = fields
		}
	}
	if _, ok := body["campaign"]; !ok {
		return nil, validationError("a campaign is required: --aff-campaign-id, or --aff-campaign-name, --aff-campaign-url and --aff-campaign-payout").
			WithHint("`p202 campaign list` shows the campaigns there are.")
	}
	return body, nil
}
