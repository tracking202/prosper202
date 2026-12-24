package cmd

import (
	"encoding/json"
	"errors"
	"strconv"

	"p202/internal/api"
	"p202/internal/output"

	"github.com/spf13/cobra"
)

// `p202 system edge`: an edge in front of the install answers visitors itself
// and sends their clicks here afterwards. These commands make its key and
// show what it has sent; the edge itself calls /api/v3/edge/... with the key.

// systemEdgeRefusalsMax is the limit EdgeController::refusals() takes.
const systemEdgeRefusalsMax = 500

// systemEdgeError is systemAdminError() for a path newer than the rest of the
// Administration API.
func systemEdgeError(err error) error {
	var apiErr *api.APIError
	if errors.As(err, &apiErr) && apiErr.Status == 404 {
		return withHint(err, "This server takes no clicks from an edge: that needs Prosper202 1.9.82. `p202 system version` says what it runs.")
	}
	return err
}

func systemEdgeGet(path string, params map[string]string) error {
	c, err := api.NewFromConfig()
	if err != nil {
		return err
	}
	data, err := c.Get(path, params)
	if err != nil {
		return systemEdgeError(err)
	}
	return render(data)
}

var systemEdgeCmd = &cobra.Command{
	Use:   "edge",
	Short: "An edge that redirects visitors for this install: its key, and the clicks it has sent",
	Long: "An edge (a worker close to your visitors) can answer tracking links itself and send the clicks\n" +
		"to this install afterwards. It signs in with an edge key, which opens the edge's own endpoints\n" +
		"and nothing else. An install with no edge key takes nothing from an edge.\n\n" + systemSettingsNeeds + ".",
}

var systemEdgeShowCmd = &cobra.Command{
	Use:   "show",
	Short: "Whether an edge is set up, and the clicks it has sent",
	Long: "Each key is shown by its first characters, never whole. enabled is true while a key works.\n" +
		"clicks_stored counts every click an edge sent that was stored; clicks_refused the clicks\n" +
		"`p202 system edge refusals` lists. highest_click_id and highest_fallback_click_id are the highest\n" +
		"ids stored of the edge's two ranges, null for none yet; updated_at is when one was last stored.\n" +
		"Edge clicks from before clicks_deleted_before are not taken: the install deleted its clicks up to then.",
	Example: "  p202 system edge show --json",
	Args:    cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		return systemEdgeGet("system/edge", nil)
	},
}

var systemEdgeRefusalsCmd = &cobra.Command{
	Use:   "refusals",
	Short: "Edge clicks refused, and why",
	Long: "A refused click is not in any report. reason is invalid, id_out_of_range, conflict (the id is\n" +
		"stored with other contents), tracker_unknown, not_the_accounts, deleted (the install deleted its\n" +
		"clicks from that time), click_unknown (a re-click whose click is not held) or value_refused. The\n" +
		"install keeps the latest 10,000.",
	Example: "  p202 system edge refusals --limit 20 --json",
	Args:    cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		params := map[string]string{}
		if cmd.Flags().Changed("limit") {
			v, _ := cmd.Flags().GetString("limit")
			if n, err := strconv.Atoi(v); err != nil || n < 1 || n > systemEdgeRefusalsMax || strconv.Itoa(n) != v {
				return validationError("--limit is a whole number from 1 to %d, not %q", systemEdgeRefusalsMax, v).
					WithHint("Read more than %d with --offset.", systemEdgeRefusalsMax)
			}
			params["limit"] = v
		}
		if cmd.Flags().Changed("offset") {
			v, _ := cmd.Flags().GetString("offset")
			if n, err := strconv.Atoi(v); err != nil || n < 0 || strconv.Itoa(n) != v {
				return validationError("--offset is a whole number from 0, not %q", v).
					WithHint("It is how many refusals to skip: --offset 0 starts at the latest.")
			}
			params["offset"] = v
		}
		return systemEdgeGet("system/edge/refusals", params)
	},
}

var systemEdgeKeyCmd = &cobra.Command{
	Use:   "key",
	Short: "Make, replace or revoke the key the edge signs in with",
}

var systemEdgeKeyCreateCmd = &cobra.Command{
	Use:   "create",
	Short: "Connect an edge: create or replace its key, shown once",
	Long: "The key is shown once: the install keeps only its SHA-256. Making another replaces it: the one\n" +
		"before goes on working for 24 hours, so the edge can be given the new one without a gap.\n\n" +
		"install_token_key, answered with it, signs the app-install tokens of the edge's clicks. It stays\n" +
		"the same until the keys are revoked.\n\n" +
		"Cannot be staged. " + systemSettingsNeeds + ", and system:write.",
	Example: "  p202 system edge key create --json",
	Args:    cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := refuseStagedSystem(cmd); err != nil {
			return err
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Post("system/edge/key", map[string]interface{}{})
		if err != nil {
			return systemEdgeError(err)
		}
		if err := render(data); err != nil {
			return err
		}
		output.Success("Give key and install_token_key to the edge now; the key cannot be shown again.")
		return nil
	},
}

var systemEdgeKeyRevokeCmd = &cobra.Command{
	Use:   "revoke",
	Short: "Revoke every edge key at once",
	Long: "Clicks the edge has not sent yet stay with it until it is given a new key. Clicks already\n" +
		"stored are kept.\n\n" +
		"Cannot be staged. " + systemSettingsNeeds + ", and system:write.",
	Example: "  p202 system edge key revoke --force",
	Args:    cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := refuseStagedSystem(cmd); err != nil {
			return err
		}
		if force, _ := cmd.Flags().GetBool("force"); !force {
			ok, err := confirmAction(cmd, "Revoke every edge key? The edge can send no click until it has a new one.")
			if err != nil {
				return err
			}
			if !ok {
				output.Success("Nothing was revoked.")
				return nil
			}
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.DeleteReturning("system/edge/key")
		if err != nil {
			return systemEdgeError(err)
		}
		var answer struct {
			Data struct {
				Revoked *int `json:"revoked"`
			} `json:"data"`
		}
		err = json.Unmarshal(data, &answer)
		if err == nil && answer.Data.Revoked == nil {
			err = errors.New("no data.revoked")
		}
		if err != nil {
			return systemMalformed("how many edge keys were revoked", err)
		}
		if err := render(data); err != nil {
			return err
		}
		if *answer.Data.Revoked == 0 {
			output.Success("No edge key was working; nothing changed.")
			return nil
		}
		output.Success("%d edge key(s) revoked.", *answer.Data.Revoked)
		return nil
	},
}

func init() {
	systemEdgeRefusalsCmd.Flags().String("limit", "", "How many to list, 1-500 (default 50)")
	systemEdgeRefusalsCmd.Flags().String("offset", "", "How many to skip (default 0)")
	systemEdgeKeyRevokeCmd.Flags().BoolP("force", "f", false, "Revoke without asking")
	systemEdgeKeyCmd.AddCommand(systemEdgeKeyCreateCmd, systemEdgeKeyRevokeCmd)
	systemEdgeCmd.AddCommand(systemEdgeShowCmd, systemEdgeKeyCmd, systemEdgeRefusalsCmd)
	systemCmd.AddCommand(systemEdgeCmd)
}
