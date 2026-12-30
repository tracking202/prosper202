package cmd

import (
	"encoding/json"
	"errors"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

const offerPoolPath = "ltv/offer-pools"

func offerPoolParams(cmd *cobra.Command) map[string]string {
	params := map[string]string{}
	if cmd.Flags().Changed("pool") {
		params["pool"], _ = cmd.Flags().GetString("pool")
	}
	return params
}

func offerPoolRun(cmd *cobra.Command, args []string) error {
	apply := cmd.Name() == "apply"
	compare := cmd.Name() == "compare"
	body := map[string]any{}
	if apply {
		revision, _ := cmd.Flags().GetInt("revision")
		if !cmd.Flags().Changed("revision") || revision < 0 {
			return validationError("missing or negative --revision").WithHint("Use the revision from p202 ltv offer-pools show.")
		}
		body["revision"] = revision
	} else if compare {
		for _, name := range []string{"revision", "limit", "after"} {
			if !cmd.Flags().Changed(name) {
				continue
			}
			v, _ := cmd.Flags().GetInt(name)
			if v < 0 || (name == "limit" && (v < 1 || v > 20)) {
				return validationError("invalid --%s", name).WithHint("Use a limit from 1 to 20 and nonnegative IDs and revisions.")
			}
			body[name] = v
		}
		if body["after"] != nil && body["after"] != 0 && body["revision"] == nil {
			return validationError("--after requires --revision").WithHint("Keep the first page's revision and draft for all pages.")
		}
	} else {
		for k, v := range offerPoolParams(cmd) {
			body[k] = v
		}
		if id, ok, err := ltvPositiveID(cmd, "customer-id", ltvCustomerListHint); err != nil {
			return err
		} else if ok {
			body["customer_id"] = id
		}
	}
	if cmd.Flags().Changed("policy") || cmd.Flags().Changed("file") {
		raw, _ := cmd.Flags().GetString("policy")
		if cmd.Flags().Changed("file") {
			if cmd.Flags().Changed("policy") {
				return validationError("--policy and --file are exclusive").WithHint("Choose one JSON source.")
			}
			file, _ := cmd.Flags().GetString("file")
			b, err := readLtvInput("--file", file)
			if err != nil {
				return err
			}
			raw = string(b)
		}
		var policy map[string]json.RawMessage
		if json.Unmarshal([]byte(raw), &policy) != nil || policy["pools"] == nil || policy["offers"] == nil {
			return validationError("invalid offer policy").WithHint("Supply the policy object with pools and offers arrays from p202 ltv offer-pools show.")
		}
		body["policy"] = json.RawMessage(raw)
	} else if apply {
		return validationError("missing policy").WithHint("Use --policy or --file to supply the complete policy.")
	}
	client, err := api.NewFromConfig()
	if err != nil {
		return err
	}
	var response []byte
	if apply {
		response, err = client.Put(offerPoolPath, body)
	} else {
		response, err = client.Post(offerPoolPath+"/"+cmd.Name(), body)
	}
	if err != nil {
		var apiErr *api.APIError
		if errors.As(err, &apiErr) && refusalStatus(apiErr) == 409 {
			if compare {
				return withHint(err, "Restart the comparison without --after or --revision. Discard results from earlier pages.")
			}
			return withHint(err, "Read p202 ltv offer-pools show again, merge your edits and preview before applying.")
		}
		return err
	}
	return render(response)
}

func init() {
	group := &cobra.Command{Use: "offer-pools", Short: "Manage the businesses and offers eligible for next-offer recommendations"}
	show := &cobra.Command{Use: "show", Short: "Read the current revision, policy, campaigns, categories, products and subscription plans", Args: cobra.NoArgs,
		RunE: func(cmd *cobra.Command, args []string) error { return ltvGet(offerPoolPath, nil) }}
	preview := &cobra.Command{Use: "preview", Short: "Validate a draft or explain current decisions without recording a delivery", Args: cobra.NoArgs, RunE: offerPoolRun}
	apply := &cobra.Command{Use: "apply", Short: "Publish a complete policy at its current revision", Args: cobra.NoArgs, RunE: ltvWrite(offerPoolRun)}
	compare := &cobra.Command{Use: "compare", Short: "Explain cohort offer changes", Args: cobra.NoArgs, RunE: offerPoolRun}
	compare.Flags().Int("after", 0, "Previous next_after, with the same revision and draft")
	compare.Flags().Int("revision", 0, "Saved policy revision from the first page")
	compare.Flags().Int("limit", 10, "Customers per page (1 to 20)")
	for _, command := range []*cobra.Command{preview, compare, apply} {
		command.Flags().String("policy", "", "Complete JSON object with pools and offers arrays, as returned by show")
		command.Flags().String("file", "", "Read the policy from a JSON file or - for stdin")
	}
	preview.Flags().String("customer-id", "", "Customer to simulate (from `p202 ltv customers`; omit to validate only)")
	apply.Flags().Int("revision", 0, "Revision returned by show, including 0 for first setup")
	group.AddCommand(show, preview, compare, apply)
	ltvCmd.AddCommand(group)
	get := &cobra.Command{Use: "get <customer-id>", Short: "Read one eligible next offer without logging an impression", Args: cobra.ExactArgs(1),
		RunE: func(cmd *cobra.Command, args []string) error {
			id, err := ltvPathID(args[0], "customer id", ltvCustomerListHint)
			if err != nil {
				return err
			}
			return ltvGet("ltv/customers/"+id+"/next-offer", offerPoolParams(cmd))
		}}
	ltvNextOfferCmd.AddCommand(get)
	for _, command := range []*cobra.Command{preview, get, ltvNextOfferImpressionCmd, ltvEngagementCmd} {
		command.Flags().String("pool", "", "Source pool key (omit to infer from customer history)")
	}
}
