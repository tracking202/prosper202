package cmd

import (
	"encoding/json"
	"fmt"
	"strconv"
	"strings"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// Saved postbacks (Setup > Postback / Pixel, /conversions/postbacks): one
// per network, each with an id its URLs carry (p202_postback) and its own
// mode, token and signing secret.

// savedPostbackModes are what a saved postback's mode takes: its own, or
// SavedPostbacksController::ACCOUNT for the account's.
var savedPostbackModes = append(append([]string{}, postbackAuthModes...), "account")

const savedPostbackListHint = "`p202 conversion saved-postback list` shows your saved postbacks and their ids."

var conversionSavedPostbackCmd = &cobra.Command{
	Use:   "saved-postback",
	Short: "Saved postbacks: one per network, each with its own URL id, token, signing secret and mode",
	Long: "A saved postback's URLs carry its own id (p202_postback) and token, so one network's can be\n" +
		"replaced, required or stopped without touching the others. Print its URL with\n" +
		"`p202 conversion postback-url --postback-id <id>`. A request naming one is checked against that\n" +
		"one alone: a deleted or unknown id is refused, never checked against your account's setting.\n" +
		"URLs that name none follow the account's (`p202 conversion postback-auth`), which a new saved\n" +
		"postback also starts with. Needs a role with access_to_api_integrations.",
}

func savedPostbackNoStaged(name string) error {
	if api.StagedMode() {
		return validationError("--staged cannot apply to `conversion saved-postback %s`: the route is not stageable, since its answer can carry a credential", name).
			WithHint("Run it without --staged.")
	}
	return nil
}

func savedPostbackID(raw string) error {
	if !positiveIDPattern.MatchString(raw) {
		return validationError("the postback id must be a positive integer, got %q", raw).WithHint("%s", savedPostbackListHint)
	}
	return nil
}

// savedPostbackError adds the next step to what the server refused.
func savedPostbackError(err error) error {
	var apiErr *api.APIError
	if !asAPIError(err, &apiErr) {
		return err
	}
	switch apiErr.Status {
	case 403:
		return withHint(err, "%s", "Saved postbacks need a role with access_to_api_integrations and a key with conversions:write, as Account > API Integrations does.")
	case 404:
		if strings.HasPrefix(apiErr.Message, "Saved postback ") {
			return withHint(err, "%s", savedPostbackListHint)
		}
		return withHint(err, "%s", "This server may be from before 1.9.81, which added saved postbacks: `p202 system version` shows its version. `p202 conversion postback-auth` covers the whole account.")
	}
	return err
}

// savedPostbackRequest makes one request and renders its answer.
func savedPostbackRequest(send func(c *api.Client) ([]byte, error)) error {
	c, err := api.NewFromConfig()
	if err != nil {
		return err
	}
	data, err := send(c)
	if err != nil {
		return savedPostbackError(err)
	}
	return render(data)
}

var conversionSavedPostbackListCmd = &cobra.Command{
	Use:   "list",
	Short: "List your saved postbacks and what each requires",
	Args:  cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		return savedPostbackRequest(func(c *api.Client) ([]byte, error) {
			return lookupGet(c)("conversions/postbacks", nil)
		})
	},
}

var conversionSavedPostbackGetCmd = &cobra.Command{
	Use:   "get <postback_id>",
	Short: "Show a saved postback, its token and signing secret",
	Args:  cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := savedPostbackID(args[0]); err != nil {
			return err
		}
		return savedPostbackRequest(func(c *api.Client) ([]byte, error) {
			return lookupGet(c)("conversions/postbacks/"+args[0], nil)
		})
	},
}

var conversionSavedPostbackCreateCmd = &cobra.Command{
	Use:   "create",
	Short: "Save a postback for one network, with its own URL and token",
	Long: "Makes the postback with an id, a token and a signing secret of its own. Without --mode, or with\n" +
		"--mode account, it takes your account's mode; --mode off, token or signed sets it individually,\n" +
		"and then `apply-mode` leaves it alone. Print the URL to give the network with\n" +
		"`p202 conversion postback-url --postback-id <id>`.",
	Example: "  p202 conversion saved-postback create --name \"MaxBounty\"\n" +
		"  p202 conversion saved-postback create --name \"In-house server\" --mode signed",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := savedPostbackNoStaged("create"); err != nil {
			return err
		}
		name, _ := cmd.Flags().GetString("name")
		if strings.TrimSpace(name) == "" {
			return validationError("--name is required: the network or server that will call this postback").
				WithHint("%s", "For example `p202 conversion saved-postback create --name \"MaxBounty\"`.")
		}
		body := map[string]interface{}{"name": name}
		if cmd.Flags().Changed("mode") {
			body["mode"] = enumValue(cmd, "mode")
		}
		key, _ := cmd.Flags().GetString("idempotency-key")
		return savedPostbackRequest(func(c *api.Client) ([]byte, error) {
			if key != "" {
				return c.PostIdempotent("conversions/postbacks", body, key)
			}
			return c.Post("conversions/postbacks", body)
		})
	},
}

var conversionSavedPostbackUpdateCmd = &cobra.Command{
	Use:   "update <postback_id>",
	Short: "Rename a saved postback or change what it requires",
	Long: "--mode off, token or signed sets this postback individually; --mode account makes it take your\n" +
		"account's mode again. Its id, token and signing secret stay, so its URLs keep working. Look at\n" +
		"`p202 conversion saved-postback readiness <id>` before a stricter mode.",
	Example: "  p202 conversion saved-postback update 3 --mode token\n" +
		"  p202 conversion saved-postback update 3 --name \"MaxBounty EU\"",
	Args: cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := savedPostbackID(args[0]); err != nil {
			return err
		}
		if err := savedPostbackNoStaged("update"); err != nil {
			return err
		}
		body := map[string]interface{}{}
		if cmd.Flags().Changed("name") {
			body["name"], _ = cmd.Flags().GetString("name")
		}
		if cmd.Flags().Changed("mode") {
			body["mode"] = enumValue(cmd, "mode")
		}
		if len(body) == 0 {
			return validationError("nothing to change: pass --name, --mode or both").
				WithHint("`p202 conversion saved-postback get %s` shows what it has now.", args[0])
		}
		return savedPostbackRequest(func(c *api.Client) ([]byte, error) { return c.Put("conversions/postbacks/"+args[0], body) })
	},
}

var conversionSavedPostbackDeleteCmd = &cobra.Command{
	Use:   "delete <postback_id>",
	Short: "Delete a saved postback: requests that name it are refused",
	Long: "Erases its token and signing secret. Requests that name it are refused, whatever your account's\n" +
		"setting is, so move the network to another URL first. Conversions it recorded stay.",
	Args: cobra.MaximumNArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		for _, a := range args {
			if err := savedPostbackID(a); err != nil {
				return err
			}
		}
		if err := savedPostbackNoStaged("delete"); err != nil {
			return err
		}
		return runBulkOrSingleDelete(cmd, args, deleteSpec{
			endpoint:    "conversions/postbacks",
			noun:        "saved postback",
			plural:      "saved postbacks",
			cascadeOne:  " (requests that name it will be refused)",
			cascadeMany: " (requests that name them will be refused)",
			idsHintText: savedPostbackListHint,
			explain:     savedPostbackError,
		})
	},
}

var conversionSavedPostbackReadinessCmd = &cobra.Command{
	Use:   "readiness <postback_id>",
	Short: "Who a stricter mode of a saved postback would refuse",
	Long: "The same report as `p202 conversion postback-auth readiness`, of the requests whose URL names\n" +
		"this postback. safe_to_require_token is null, not true, when none arrived.",
	Args: cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := savedPostbackID(args[0]); err != nil {
			return err
		}
		return savedPostbackRequest(func(c *api.Client) ([]byte, error) {
			return lookupGet(c)("conversions/postbacks/"+args[0]+"/readiness", nil)
		})
	},
}

var conversionSavedPostbackRotateCmd = &cobra.Command{
	Use:   "rotate <postback_id>",
	Short: "Replace a saved postback's token or signing secret",
	Long: "Makes a new --credential (token, the default, or signing_secret) for this postback only. The old\n" +
		"one keeps working for --grace-hours (default 168, a week; at most 720); 0 stops it at once, for\n" +
		"one that leaked. No other postback, nor your account's own token, changes.",
	Example: "  p202 conversion saved-postback rotate 3\n" +
		"  p202 conversion saved-postback rotate 3 --credential signing_secret --grace-hours 0",
	Args: cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := savedPostbackID(args[0]); err != nil {
			return err
		}
		if err := savedPostbackNoStaged("rotate"); err != nil {
			return err
		}
		body, err := postbackRotation(cmd)
		if err != nil {
			return err
		}
		return savedPostbackRequest(func(c *api.Client) ([]byte, error) {
			return c.Post("conversions/postbacks/"+args[0]+"/rotate", body)
		})
	},
}

var conversionSavedPostbackApplyModeCmd = &cobra.Command{
	Use:   "apply-mode",
	Short: "Apply the account's mode to saved postbacks not set individually",
	Long: "Puts the account's mode (`p202 conversion postback-auth get`) on every saved postback that was\n" +
		"not set individually. The ones that were are listed under left_alone and keep theirs; name them\n" +
		"with --override-ids to make them follow the account too. --dry-run shows the same lists and\n" +
		"changes nothing.",
	Example: "  p202 conversion saved-postback apply-mode --dry-run\n" +
		"  p202 conversion saved-postback apply-mode --override-ids 3,5",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := savedPostbackNoStaged("apply-mode"); err != nil {
			return err
		}
		body := map[string]interface{}{}
		if cmd.Flags().Changed("override-ids") {
			raw, _ := cmd.Flags().GetString("override-ids")
			ids := []int{}
			for _, part := range strings.Split(raw, ",") {
				part = strings.TrimSpace(part)
				id, err := strconv.Atoi(part)
				if err != nil || !positiveIDPattern.MatchString(part) {
					return validationError("--override-ids takes postback ids separated by commas, got %q", raw).WithHint("%s", savedPostbackListHint)
				}
				ids = append(ids, id)
			}
			body["override_ids"] = ids
		}
		params := map[string]string{}
		if dry, _ := cmd.Flags().GetBool("dry-run"); dry {
			params["dry_run"] = "1"
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.PostUpdate("conversions/postbacks/apply-mode", params, body)
		if err != nil {
			return savedPostbackError(err)
		}
		return renderAppliedMode(data)
	},
}

// renderAppliedMode draws one line per postback, saying what became of it;
// JSON passes the answer through.
func renderAppliedMode(data []byte) error {
	if jsonOutput || ndjsonOutput || quietOutput {
		return render(data)
	}
	type postback struct {
		ID   int    `json:"postback_id"`
		Name string `json:"name"`
		Mode string `json:"mode"`
	}
	var answer struct {
		Data struct {
			DryRun    bool       `json:"dry_run"`
			Mode      string     `json:"mode"`
			Changed   []postback `json:"changed"`
			LeftAlone []postback `json:"left_alone"`
			Already   []postback `json:"already"`
		} `json:"data"`
	}
	if err := json.Unmarshal(data, &answer); err != nil {
		return fmt.Errorf("reading what was applied: %w", err)
	}
	changed := "changed"
	if answer.Data.DryRun {
		changed = "would change"
	}
	rows := []map[string]interface{}{}
	for _, group := range []struct {
		result string
		of     []postback
	}{{changed, answer.Data.Changed}, {"left alone: set individually", answer.Data.LeftAlone}, {"already the account's", answer.Data.Already}} {
		for _, p := range group.of {
			rows = append(rows, map[string]interface{}{"postback_id": p.ID, "name": p.Name, "mode_before": p.Mode,
				"account_mode": answer.Data.Mode, "result": group.result})
		}
	}
	return renderRows(rows)
}

func init() {
	for _, c := range []*cobra.Command{conversionSavedPostbackCreateCmd, conversionSavedPostbackUpdateCmd} {
		c.Flags().String("name", "", "Its name, up to 100 characters: the network or server that calls it")
		c.Flags().String("mode", "", "What its requests must carry ({values}); account takes your account's mode")
		enumFlag(c, "mode", newEnum(savedPostbackModes))
	}
	registerIdempotencyKeyFlag(conversionSavedPostbackCreateCmd)
	registerDeleteFlags(conversionSavedPostbackDeleteCmd, "saved postback")
	registerPostbackRotationFlags(conversionSavedPostbackRotateCmd)
	conversionSavedPostbackApplyModeCmd.Flags().String("override-ids", "", "Saved postbacks set individually that should follow the account again (comma-separated ids)")
	conversionSavedPostbackApplyModeCmd.Flags().Bool("dry-run", false, "List what would change and what would be left alone; change nothing")
	conversionSavedPostbackCmd.AddCommand(conversionSavedPostbackListCmd, conversionSavedPostbackGetCmd, conversionSavedPostbackCreateCmd,
		conversionSavedPostbackUpdateCmd, conversionSavedPostbackDeleteCmd, conversionSavedPostbackReadinessCmd,
		conversionSavedPostbackRotateCmd, conversionSavedPostbackApplyModeCmd)
	conversionCmd.AddCommand(conversionSavedPostbackCmd)
}
