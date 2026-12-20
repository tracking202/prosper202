package cmd

import (
	"github.com/spf13/cobra"
	"io"
	"os"
	"p202/internal/api"
)

func trackingPlanSchema() mcpProperty {
	return mcpProperty{Type: "object", Description: "Version 1 object with version, campaign_id, steps (name, trigger.event, after by name, optional sample, sample_revenue and conversion), and optional journeys (visit_id, events, expect). Use source server and saved true after commit. Hosted limit 5,000 JSON values. For larger plans use p202 goal plan with a file."}
}

func runGoalPlan(cmd *cobra.Command, args []string) error {
	raw, _ := cmd.Flags().GetString("plan")
	file, _ := cmd.Flags().GetString("file")
	if (raw == "") == (file == "") {
		return validationError("pass exactly one of --file or --plan")
	}
	data := []byte(raw)
	var err error
	if file == "-" {
		data, err = io.ReadAll(os.Stdin)
	} else if file != "" {
		data, err = os.ReadFile(file)
	}
	if err != nil {
		return validationError("reading plan: %v", err)
	}
	var plan map[string]interface{}
	if err := decodeOneJSON(data, &plan); err != nil || plan == nil {
		return validationError("expected one JSON plan object")
	}
	if dup, err := jsonDuplicateKey(data, "plan"); err == nil && dup != "" {
		return validationError("%s is given twice", dup).WithHint("Keep one value for each plan field, then preview again.")
	}
	body := map[string]interface{}{"plan": plan}
	if cmd.Name() == "apply" {
		if api.StagedMode() {
			return validationError("a goal plan cannot be staged").WithHint("Preview it and use a direct write connection to apply.")
		}
		approval, _ := cmd.Flags().GetString("approval")
		if len(approval) != 64 {
			return validationError("use --approval from the goal plan preview")
		}
		body["approval"] = approval
	}
	c, err := api.NewFromConfig()
	if err != nil {
		return err
	}
	out, err := c.Post("goals/plan/"+cmd.Name(), body)
	if err != nil {
		return hintGoalError(err)
	}
	return render(out)
}

func init() {
	group := &cobra.Command{Use: "plan", Short: "Website tracking plans"}
	preview := &cobra.Command{Use: "preview", Short: "Test a website tracking plan", Args: cobra.NoArgs, RunE: runGoalPlan}
	apply := &cobra.Command{Use: "apply", Short: "Apply reviewed website goals", Args: cobra.NoArgs, RunE: runGoalPlan}
	apply.Flags().String("approval", "", "Digest from preview")
	for _, cmd := range []*cobra.Command{preview, apply} {
		cmd.Flags().String("plan", "", "JSON website plan")
		cmd.Flags().StringP("file", "F", "", "Plan JSON file or - for stdin")
		group.AddCommand(cmd)
	}
	goalCmd.AddCommand(group)
}
