package cmd

import (
	"encoding/json"
	"regexp"
	"strings"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

const offerTestPath = "ltv/offer-tests"

func offerTestRun(cmd *cobra.Command, args []string) error {
	value := func(name string) string {
		v, _ := cmd.Flags().GetString(name)
		return v
	}
	action := cmd.Name()
	params := map[string]string{}
	body := map[string]any{}
	if action == "discover" {
		if _, supplied, err := ltvPositiveID(cmd, "campaign", "Choose a campaign from ltv offer-pools show."); err != nil {
			return err
		} else if supplied {
			params["campaign"] = value("campaign")
		}
		if cmd.Flags().Changed("after") {
			after := value("after")
			if !regexp.MustCompile("^[0-9a-f]{64}$").MatchString(after) {
				return validationError("invalid --after").WithHint("Use next_after from offer-tests discover, or omit --after to restart.")
			}
			params["after"] = after
		}
		return ltvGet(offerTestPath, params)
	}
	if action != "preview" {
		if strings.TrimSpace(value("approval")) == "" {
			return validationError("missing --approval").WithHint("Use the approval returned by preview.")
		}
		body["approval"] = value("approval")
	}
	switch action {
	case "report":
		for _, key := range []string{"approval", "decision", "after", "limit"} {
			if cmd.Flags().Changed(key) {
				params[key] = value(key)
			}
		}
		return ltvGet(offerTestPath+"/report", params)
	case "preview", "publish":
		if cmd.Flags().Changed("file") == cmd.Flags().Changed("plan") {
			return validationError("supply exactly one of --file and --plan").WithHint("Use the same plan for preview and publish.")
		}
		raw := []byte(value("plan"))
		if cmd.Flags().Changed("file") {
			b, err := readLtvInput("--file", value("file"))
			if err != nil {
				return err
			}
			raw = b
		}
		var plan map[string]json.RawMessage
		if err := json.Unmarshal(raw, &plan); err != nil || plan == nil {
			return validationError("invalid offer test plan").WithHint("Supply a JSON object from the reviewed plan.")
		}
		body["plan"] = json.RawMessage(raw)
	case "shown":
		if strings.TrimSpace(value("receipt")) == "" {
			return validationError("missing --receipt").WithHint("Use the signed receipt from the delivered Maxx page.")
		}
		body["receipt"] = value("receipt")
		consent, _ := cmd.Flags().GetBool("consent")
		if consent && !cmd.Flags().Changed("rendered") {
			return validationError("missing --rendered").WithHint("Use --rendered for a successful render or --rendered=false for a failed one.")
		}
		body["consent"] = consent
		body["rendered"], _ = cmd.Flags().GetBool("rendered")
	}
	if action == "shown" || action == "preview" {
		if id, ok, err := ltvPositiveID(cmd, "customer-id", ltvCustomerListHint); err != nil {
			return err
		} else if ok {
			body["customer_id"] = id
		} else if action == "shown" {
			return validationError("missing --customer-id").WithHint("Use the customer identified by your server.")
		}
	}
	client, err := api.NewFromConfig()
	if err != nil {
		return err
	}
	data, err := client.Post(offerTestPath+"/"+action, body)
	if err != nil {
		return err
	}
	return render(data)
}

func init() {
	// Hidden while the install holds offer tests (Prosper202\Install\HeldFeatures).
	group := &cobra.Command{Use: "offer-tests", Hidden: true, Short: "Measure goal and payment outcomes for offers shown by Maxx"}
	for _, spec := range []struct {
		name, help string
		write      bool
	}{
		{"discover", "List the paired site, pools, tests and current campaign goals", false},
		{"preview", "Review eligibility, page variants and the approval without showing an offer", false},
		{"publish", "Activate the previewed measurement plan for a running Maxx experiment", true},
		{"shown", "Record a consented delivery using a signed Maxx receipt", true},
		{"report", "Read a page of results or trace a decision and its refunds", false},
		{"pause", "Stop new decisions locally and check whether to pause the Maxx experiment", true},
	} {
		cmd := &cobra.Command{Use: spec.name, Short: spec.help, Args: cobra.NoArgs, RunE: offerTestRun}
		if spec.write {
			cmd.RunE = ltvWrite(offerTestRun)
		}
		f := cmd.Flags()
		if spec.name != "discover" && spec.name != "preview" {
			f.String("approval", "", "Plan approval digest")
		}
		if spec.name == "preview" || spec.name == "shown" {
			f.String("customer-id", "", "Customer ID for this offer (from `p202 ltv customers`)")
		}
		switch spec.name {
		case "discover":
			f.String("campaign", "", "Campaign ID for the goal catalog")
			f.String("after", "", "Previous next_after")
		case "preview", "publish":
			f.String("plan", "", "JSON object with versioned goals, offer, experiment and measurement windows")
			f.String("file", "", "Read the plan from a file or - for stdin")
		case "shown":
			f.String("receipt", "", "Signed receipt from the page")
			f.Bool("consent", false, "Visitor permitted measurement")
			f.Bool("rendered", false, "With --consent, pass true or false")
		case "report":
			f.String("decision", "", "Opaque decision ID for one trace")
			f.String("after", "", "Position returned on the previous page")
			f.String("limit", "", "Number of decisions per page, 1–100")
		}
		group.AddCommand(cmd)
	}
	ltvCmd.AddCommand(group)
}
