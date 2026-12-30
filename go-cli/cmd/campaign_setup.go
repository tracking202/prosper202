package cmd

import (
	"encoding/json"
	"fmt"
	"os"
	"strconv"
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
	{"ppc_network", "ppc-network-id", "p202 ppc-network list", []string{"ppc-network-name"}},
	{"ppc_account", "ppc-account-id", "p202 ppc-account list", []string{"ppc-account-name"}},
	{"campaign", "aff-campaign-id", "p202 campaign list", []string{"aff-campaign-name", "aff-campaign-url", "aff-campaign-payout"}},
	{"landing_page", "landing-page-id", "p202 landing-page list", []string{"landing-page-nickname", "landing-page-url"}},
	{"tracker", "", "", []string{"click-cpc", "click-cpa"}},
}

// campaignSetupTemplates is the body's template: which side each flag names.
var campaignSetupTemplates = [][2]string{{"source", "source-template"}, {"network", "network-template"}}

// campaignSetupHints: the server names a part or a template by the body's keys.
var campaignSetupHints = []statusHint{
	{422, "template.source", "`p202 campaign templates` lists the names --source-template takes."},
	{422, "template.network", "`p202 campaign templates` lists the names --network-template takes."},
	{422, "ppc_network", "`p202 ppc-network list` shows the traffic sources: use one with --ppc-network-id, or give a new one its own --ppc-network-name."},
	{422, "ppc_account", "`p202 ppc-account list` shows the traffic source accounts: use one with --ppc-account-id, or make one with --ppc-account-name."},
	{422, "aff_network", "`p202 aff-network list` shows the categories: use one with --aff-network-id, or make one with --aff-network-name."},
	{422, "campaign.aff_campaign_url", "Give --aff-campaign-url the offer's link, with [[subid]] in the parameter your network reports back."},
}

// campaignSetupAnswer is the part of the answer the text output prints.
type campaignSetupAnswer struct {
	Data struct {
		Created []string `json:"created"`
		Reused  []string `json:"reused"`
		Link    struct {
			DirectURL string `json:"direct_url"`
		} `json:"link"`
		Template *struct {
			Source   string   `json:"source"`
			Network  string   `json:"network"`
			Warnings []string `json:"warnings"`
		} `json:"template"`
		Postback *struct {
			URL        string   `json:"url"`
			Incomplete string   `json:"incomplete"`
			Recovered  string   `json:"recovered"`
			Notes      []string `json:"notes"`
		} `json:"postback"`
	} `json:"data"`
}

// printCampaignSetup prints what was made and the two URLs to paste.
func printCampaignSetup(data []byte) error {
	var answer campaignSetupAnswer
	var parts struct {
		Data map[string]json.RawMessage `json:"data"`
	}
	err := json.Unmarshal(data, &answer)
	if err == nil {
		err = json.Unmarshal(data, &parts)
	}
	if err != nil || answer.Data.Link.DirectURL == "" {
		return render(data)
	}
	d := answer.Data
	named := func(keys []string) string {
		var out []string
		for _, key := range keys {
			label, id := strings.ReplaceAll(key, "_", " "), ""
			for _, part := range campaignSetupParts {
				if part.key == key {
					var record map[string]interface{}
					if json.Unmarshal(parts.Data[key], &record) == nil {
						field := strings.ReplaceAll(part.idFlag, "-", "_")
						if field == "" {
							field = key + "_id"
						}
						if n, ok := record[field].(float64); ok {
							id = " " + strconv.FormatInt(int64(n), 10)
						}
					}
					label = campaignSetupLabels[key]
				}
			}
			out = append(out, label+id)
		}
		return strings.Join(out, ", ")
	}
	fmt.Println("Created: " + named(d.Created))
	if len(d.Reused) > 0 {
		fmt.Println("Used, not changed: " + named(d.Reused))
	}
	fmt.Println("\nTracking link, for your ad:\n  " + d.Link.DirectURL)
	if d.Postback != nil && d.Template != nil {
		if d.Postback.URL != "" {
			fmt.Println("\nPostback URL, for " + d.Template.Network + ":\n  " + d.Postback.URL)
		}
		for _, note := range d.Postback.Notes {
			fmt.Println("  - " + note)
		}
		for _, note := range []string{d.Postback.Incomplete, d.Postback.Recovered} {
			if note != "" {
				fmt.Fprintln(os.Stderr, "Note: "+note)
			}
		}
	}
	if d.Template != nil {
		for _, warning := range d.Template.Warnings {
			fmt.Fprintln(os.Stderr, "Note: "+warning)
		}
	}
	return nil
}

// campaignSetupLabels is what the UI calls each part.
var campaignSetupLabels = map[string]string{
	"aff_network": "category", "ppc_network": "traffic source", "ppc_account": "traffic source account",
	"campaign": "campaign", "landing_page": "landing page", "tracker": "tracker",
}

func newCampaignSetupCmd() *cobra.Command {
	cmd := &cobra.Command{
		Use:   "setup",
		Short: "Create a campaign and its tracking link in one step",
		Long: "Takes a category, a traffic source, an account on it, a campaign and a landing page, each by the\n" +
			"id of one there is or by a new one's fields, and answers the tracking link that joins them. It is\n" +
			"all created or none of it is. Only the campaign is required; a new one needs its category,\n" +
			"and a new account its traffic source.\n\n" +
			"--source-template makes the traffic source with that ad platform's tokens, and an account on it.\n" +
			"--network-template makes the category, puts the click id in the offer URL and answers the postback\n" +
			"URL to give the network. A traffic source or category of that name you have already is used, not\n" +
			"changed. What you give yourself wins. `p202 campaign templates` lists both.",
		Example: "  p202 campaign setup --source-template meta --network-template clickbank --aff-campaign-name \"Offer\" --aff-campaign-url \"https://hop.clickbank.net/?affiliate=me&vendor=them\" --aff-campaign-payout 40\n" +
			"  p202 campaign setup --aff-network-id 3 --aff-campaign-name \"Offer\" --aff-campaign-url \"https://offer.example/?s=[[subid]]\" --aff-campaign-payout 12 --ppc-account-id 7 --click-cpc 0.25 --dry-run\n" +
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
			dryRun, _ := cmd.Flags().GetBool("dry-run")
			if dryRun {
				data, err = c.PostDryRun("campaigns/setup", body)
			} else {
				idemKey, _ := cmd.Flags().GetString("idempotency-key")
				data, err = c.PostIdempotent("campaigns/setup", body, idemKey)
			}
			if isNotFoundErr(err) {
				return withHint(err, "This server has no campaign setup: it came in Prosper202 1.9.82. Upgrade it, or make the parts in order with `p202 aff-network create`, `p202 ppc-account create`, `p202 campaign create`, `p202 landing-page create` and `p202 tracker create-with-url`.")
			}
			if err != nil {
				return withStatusHint(err, campaignSetupHints...)
			}
			if dryRun || setupMachineOutput() || quietOutput || api.StagedMode() {
				return render(data)
			}
			return printCampaignSetup(data)
		},
	}
	f := cmd.Flags()
	f.String("source-template", "", "Ad platform to make the traffic source for (from `p202 campaign templates`)")
	f.String("network-template", "", "Affiliate network the offer is from (from `p202 campaign templates`)")
	f.String("aff-network-id", "", withIDSource("aff_network_id", "Category id"))
	f.String("aff-network-name", "", "New category's name")
	f.String("ppc-network-id", "", withIDSource("ppc_network_id", "Traffic source id, for the new account"))
	f.String("ppc-network-name", "", "New traffic source's name")
	f.String("ppc-account-id", "", withIDSource("ppc_account_id", "Traffic source account id"))
	f.String("ppc-account-name", "", "New traffic source account's name")
	f.String("aff-campaign-id", "", withIDSource("aff_campaign_id", "Campaign id"))
	f.String("aff-campaign-name", "", "New campaign's name")
	f.String("aff-campaign-url", "", "New campaign's offer URL")
	f.String("aff-campaign-payout", "", "New campaign's payout")
	f.String("landing-page-id", "", withIDSource("landing_page_id", "Landing page id, one of the campaign's"))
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
	template := map[string]interface{}{}
	for _, side := range campaignSetupTemplates {
		if cmd.Flags().Changed(side[1]) {
			template[side[0]], _ = cmd.Flags().GetString(side[1])
		}
	}
	if len(template) > 0 {
		body["template"] = template
	}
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

// setupTemplateList is the part of GET /setup/templates the text output prints.
type setupTemplateList struct {
	Data struct {
		Sources []struct {
			Key       string `json:"key"`
			Name      string `json:"name"`
			Variables []struct {
				Parameter   string `json:"parameter"`
				Placeholder string `json:"placeholder"`
			} `json:"variables"`
			Notes []string `json:"notes"`
		} `json:"sources"`
		Networks []struct {
			Key         string   `json:"key"`
			Name        string   `json:"name"`
			Parameter   *string  `json:"click_id_parameter"`
			PostbackURL string   `json:"postback_url"`
			Notes       []string `json:"notes"`
		} `json:"networks"`
		Incomplete string `json:"postback_urls_incomplete"`
		Recovered  string `json:"postback_auth_recovered"`
	} `json:"data"`
}

func newCampaignTemplatesCmd() *cobra.Command {
	return &cobra.Command{
		Use:   "templates",
		Short: "List the ad platforms and networks a setup can start from",
		Long: "Lists what `p202 campaign setup` fills in for --source-template and --network-template: each ad\n" +
			"platform's tokens for the tracking link, and each network's click id parameter and your postback\n" +
			"URL for it, with what to check on their side.",
		Example: "  p202 campaign templates\n  p202 campaign setup --source-template taboola --network-template clickbank …",
		Args:    cobra.NoArgs,
		RunE: func(_ *cobra.Command, _ []string) error {
			c, err := api.NewFromConfig()
			if err != nil {
				return err
			}
			data, err := c.Get("setup/templates", nil)
			if isNotFoundErr(err) {
				return withHint(err, "This server has no setup templates: they came in Prosper202 1.9.82. Upgrade it, or make the parts yourself with `p202 campaign setup` and get the postback URL from `p202 conversion postback-url`.")
			}
			if err != nil {
				return err
			}
			var list setupTemplateList
			if setupMachineOutput() || quietOutput || json.Unmarshal(data, &list) != nil {
				return render(data)
			}
			printSetupTemplates(list)
			return nil
		},
	}
}

func printSetupTemplates(list setupTemplateList) {
	fmt.Println("Ad platforms (--source-template)")
	for _, s := range list.Data.Sources {
		fmt.Printf("\n  %s  (%s)\n", s.Key, s.Name)
		for _, v := range s.Variables {
			fmt.Printf("    %s=%s\n", v.Parameter, v.Placeholder)
		}
		for _, note := range s.Notes {
			fmt.Println("    - " + note)
		}
	}
	fmt.Println("\nNetworks (--network-template)")
	for _, n := range list.Data.Networks {
		parameter := "ask your network"
		if n.Parameter != nil {
			parameter = *n.Parameter
		}
		fmt.Printf("\n  %s  (%s)\n    click id parameter: %s\n    postback URL: %s\n", n.Key, n.Name, parameter, n.PostbackURL)
		for _, note := range n.Notes {
			fmt.Println("    - " + note)
		}
	}
	for _, note := range []string{list.Data.Incomplete, list.Data.Recovered} {
		if note != "" {
			fmt.Fprintln(os.Stderr, "Note: "+note)
		}
	}
}
