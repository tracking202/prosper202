package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"regexp"
	"strings"

	"p202/internal/api"
	"p202/internal/output"

	"github.com/spf13/cobra"
)

// The approval side of staged writes: any write run with --staged is
// recorded on the server as a change proposal instead of executing, and
// these commands are how a person (or an approval-gated harness) reviews and
// resolves the queue. Applying re-runs the write in full on the server —
// current state, current validation, the applier's key — so what was true at
// staging time is never trusted at apply time.

var changeCmd = &cobra.Command{
	Use:   "change",
	Short: "Review and resolve staged writes (proposals recorded by --staged)",
}

var changeListCmd = &cobra.Command{
	Use:   "list",
	Short: "List staged changes (yours; --all: every user's, admin only)",
	RunE: func(cmd *cobra.Command, args []string) error {
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		params := map[string]string{}
		if status, _ := cmd.Flags().GetString("status"); status != "" {
			params["status"] = status
		}
		if all, _ := cmd.Flags().GetBool("all"); all {
			params["all"] = "1"
		}
		data, err := c.Get("staged-changes", params)
		if err != nil {
			return err
		}
		return render(data)
	},
}

var changeShowCmd = &cobra.Command{
	Use:   "show <change_id>",
	Short: "Show one staged change with its payload and preview",
	Args:  cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("staged-changes/"+args[0], nil)
		if err != nil {
			return err
		}
		return render(data)
	},
}

var changeApplyCmd = &cobra.Command{
	Use:   "apply <change_id> [change_id...]",
	Short: "Apply a staged change, or several (makes the recorded write)",
	Long: "Apply a staged change. This performs the recorded write, re-validated on the\n" +
		"server against current state and this key's authorization — a propose-only\n" +
		"(`stage`-scoped) key cannot apply; the applier needs the write scope for the\n" +
		"area the change touches. Running apply IS the approval, so it confirms\n" +
		"interactively unless --force is passed. Give several ids to approve them with\n" +
		"one answer, as when an AI app proposed deleting several records.",
	Example: "  p202 change list --status staged\n" +
		"  p202 change apply chg_0a1b2c3d4e5f60718293a4b5\n" +
		"  p202 change apply chg_0a1b2c3d4e5f60718293a4b5 chg_b5a49382716050f4e3d2c1b0",
	Args: cobra.MinimumNArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		ids := uniqueIDs(args)

		force, _ := cmd.Flags().GetBool("force")
		if api.AgentMode() {
			// The server refuses this too; one from before it did would not.
			for _, id := range ids {
				if err := refuseAgentApply(c, id); err != nil {
					return err
				}
			}
		}
		if !force {
			// Show what is being approved before asking.
			if err := c.BindTaskReads(); err != nil {
				return err
			}
			said := make([]string, 0, len(ids))
			for _, id := range ids {
				obj, err := fetchStagedChange(c, id)
				if err != nil {
					return err
				}
				said = append(said, fmt.Sprintf("%s (%s)", id, changeSummary(obj)))
			}
			question := "Apply staged change " + said[0] + "?"
			if len(said) > 1 {
				question = fmt.Sprintf("Apply these %d staged changes?\n  %s\nApply all %d?", len(said), strings.Join(said, "\n  "), len(said))
			}
			ok, err := confirmAction(cmd, "%s", question)
			if err != nil {
				return err
			}
			if !ok {
				// stderr, not stdout: the go-cli contract keeps stdout empty
				// unless it carries data, so a --json caller never parses this
				// as a result. Every cancel path in crud.go does the same.
				if len(ids) > 1 {
					output.Success("Cancelled; the changes are still staged.")
				} else {
					output.Success("Cancelled; the change is still staged.")
				}
				return nil
			}
		}
		return resolveChanges(c, ids, "apply", "applied")
	},
}

// A proxy may have lost the server's answer to a write. A structured 503
// from the server (e.g. an upgrade is pending) keeps its own guidance.
func writeGatewayError(err error) *api.APIError {
	var apiErr *api.APIError
	if errors.As(err, &apiErr) && (apiErr.Status == http.StatusBadGateway || apiErr.Status == http.StatusGatewayTimeout ||
		(apiErr.Status == http.StatusServiceUnavailable && apiErr.Raw == nil)) {
		return apiErr
	}
	return nil
}

func applyAnswerLost(err error) bool {
	apiErr := writeGatewayError(err)
	if apiErr == nil {
		return false
	}
	details, _ := apiErr.Raw["details"].(map[string]interface{})
	return details["upstream"] == nil
}

// applyHint says how to find out what became of an apply whose answer was lost.
func applyHint(err error, id string) error {
	if hint := lostApplyHint(err, id); hint != "" {
		return withHint(err, "%s", hint)
	}
	return err
}

func lostApplyHint(err error, id string) string {
	if hint := adGroupCreateReconcileHint(err, "", ""); hint != "" {
		return hint
	}
	if applyAnswerLost(err) {
		return fmt.Sprintf("The change may have been applied. Run `p202 change show %s --json` and read its status and last_error before applying it again.", id)
	}
	return ""
}

var changeDiscardCmd = &cobra.Command{
	Use:   "discard <change_id> [change_id...]",
	Short: "Discard a staged change, or several, without performing it",
	Args:  cobra.MinimumNArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		return resolveChanges(c, uniqueIDs(args), "discard", "discarded")
	},
}

// uniqueIDs is ids once each, in the order given.
func uniqueIDs(ids []string) []string {
	seen := map[string]bool{}
	var out []string
	for _, id := range ids {
		if !seen[id] {
			seen[id] = true
			out = append(out, id)
		}
	}
	return out
}

func fetchStagedChange(c *api.Client, id string) (map[string]interface{}, error) {
	data, err := c.Get("staged-changes/"+id, nil)
	if err != nil {
		return nil, err
	}
	// Numbers as written: a payload is sent again, and an id is shown.
	obj, err := parseDataObjectNumbers(data)
	if err != nil {
		return nil, fmt.Errorf("parsing staged change: %w", err)
	}
	return obj, nil
}

// changeNameFields are what a record's name is stored under, as the staged
// delete's preview carries it.
var changeNameFields = []string{"aff_campaign_name", "aff_network_name", "ppc_network_name", "ppc_account_name", "landing_page_nickname", "text_ad_name", "name"}

// changeSummary is the write a change records and what it removes, as its
// preview and payload tell: an id alone does not tell the person approving
// it what goes.
func changeSummary(change map[string]interface{}) string {
	summary, _ := change["summary"].(string)
	preview, _ := change["preview"].(map[string]interface{})
	payload, _ := change["payload"].(map[string]interface{})
	record, _ := preview["record"].(map[string]interface{})
	for _, field := range changeNameFields {
		if name, _ := record[field].(string); strings.TrimSpace(name) != "" {
			return fmt.Sprintf("%s, %q", summary, mcpClip(name))
		}
	}
	for _, kind := range []string{"customer", "company"} {
		if id, given := payload["source_"+kind+"_id"]; given {
			return fmt.Sprintf("%s, which removes %s %s once its data is moved", summary, kind, mcpClip(fmt.Sprint(id)))
		}
	}
	if count, given := preview["would_remove"]; given {
		return fmt.Sprintf("%s, which deletes this many conversions: %v", summary, count)
	}
	if removes, ok := preview["removes"].([]interface{}); ok {
		return summary + ", which removes " + removedNames(preview, removes)
	}
	return summary
}

// removedNames lists what a proposed set leaves out: a redirector's rules by
// name, an offer policy's pools and rules as the server words them.
func removedNames(preview map[string]interface{}, removes []interface{}) string {
	if len(removes) == 0 {
		return "nothing"
	}
	names := map[string]string{}
	changes, _ := preview["changes"].(map[string]interface{})
	rules, _ := changes["rules"].([]interface{})
	for _, r := range rules {
		rule, _ := r.(map[string]interface{})
		if name, _ := rule["rule_name"].(string); name != "" {
			names[fmt.Sprint(rule["id"])] = name
		}
	}
	const most = 10
	var said []string
	for i, id := range removes {
		if i == most {
			said = append(said, fmt.Sprintf("and %d more", len(removes)-most))
			break
		}
		name, isRule := names[fmt.Sprint(id)]
		if isRule {
			said = append(said, fmt.Sprintf("rule %q", mcpClip(name)))
			continue
		}
		said = append(said, mcpClip(fmt.Sprint(id)))
	}
	return strings.Join(said, ", ")
}

// refuseAgentApply refuses an AI agent applying a change that removes: that
// approval is a person's.
func refuseAgentApply(c *api.Client, id string) error {
	change, err := fetchStagedChange(c, id)
	if err != nil {
		return err
	}
	method, _ := change["method"].(string)
	path, _ := change["path"].(string)
	if method != "" && path != "" && !api.Removes(method, path, change["payload"]) {
		return nil
	}
	if m := changedRuleSet.FindStringSubmatch(path); m != nil && method == "PUT" {
		// A rule set removes only what it leaves out.
		removes, err := ruleSetRemoves(c, m[1], change["payload"])
		if err != nil {
			return err
		}
		if !removes {
			return nil
		}
	}
	return validationError("change %s removes something (%s), so the user applies it, not an AI agent; it is still staged", id, changeSummary(change)).
		WithHint("Ask the user to approve it on Account › Proposed changes, or with `p202 change apply %s` in their own terminal.", id)
}

// resolveChanges applies or discards each change. One id answers as the
// server does; of several, one refused leaves the others to go on.
func resolveChanges(c *api.Client, ids []string, act, past string) (result error) {
	if len(ids) == 1 {
		data, err := c.Post("staged-changes/"+ids[0]+"/"+act, nil)
		if err != nil {
			if act == "apply" {
				return applyHint(err, ids[0])
			}
			return err
		}
		return render(data)
	}
	var done []interface{}
	var doneIDs []string
	var failures strings.Builder
	defer includeDeleteFailures(&failures, &result)
	failed := 0
	for _, id := range ids {
		data, err := c.Post("staged-changes/"+id+"/"+act, nil)
		if err != nil {
			if refused := batchRefusal(err); refused != nil {
				before := ""
				if len(doneIDs) > 0 {
					before = " (" + strings.Join(doneIDs, ", ") + ")"
				}
				return fmt.Errorf("%s %s: %d of %d %s before it%s; the rest not attempted: %w", act, id, len(doneIDs), len(ids), past, before, refused)
			}
			failed++
			fmt.Fprintf(&failures, "Failed to %s %s: %v\n", act, id, err)
			if act == "apply" {
				if hint := lostApplyHint(err, id); hint != "" {
					fmt.Fprintf(&failures, "  %s\n", hint)
				}
			}
			continue
		}
		doneIDs = append(doneIDs, id)
		obj, perr := parseDataObject(data)
		if perr != nil {
			// The server accepted it; only its answer could not be read.
			obj = map[string]interface{}{"change_id": id, "status": past}
		}
		done = append(done, obj)
	}
	if len(done) > 0 {
		encoded, err := json.Marshal(map[string]interface{}{"data": done})
		if err != nil {
			return fmt.Errorf("%s %s; encoding the answer: %w", past, strings.Join(doneIDs, ", "), err)
		}
		if err := render(encoded); err != nil {
			return err
		}
	}
	if failed > 0 {
		return partialFailureError("failed to %s %d of %d staged changes", act, failed, len(ids))
	}
	return nil
}

var changedRuleSet = regexp.MustCompile(`^/rotators/([0-9]+)/rules$`)

func init() {
	changeListCmd.Flags().String("status", "", "Filter by status")
	enumFlag(changeListCmd, "status", newEnum([]string{"staged", "applying", "applied", "discarded", "apply_interrupted"}, enumFoldCase()))
	changeListCmd.Flags().Bool("all", false, "Every user's changes, not just yours (admin only)")
	changeApplyCmd.Flags().BoolP("force", "f", false, "Skip confirmation prompt")

	changeCmd.AddCommand(changeListCmd, changeShowCmd, changeApplyCmd, changeDiscardCmd)
	rootCmd.AddCommand(changeCmd)
}
