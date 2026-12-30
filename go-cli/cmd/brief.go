package cmd

import (
	"encoding/json"
	"fmt"
	"net/http"

	"github.com/spf13/cobra"

	"p202/internal/api"
)

// Account › Weekly brief: GET /reports/weekly-brief and /users/{id}/weekly-brief.

var briefNotFound = statusHint{http.StatusNotFound, "", "Either --user-id names no user (`p202 user list`), or the server is older than Prosper202 1.9.84, which serves the weekly brief."}

var briefCmd = &cobra.Command{
	Use:   "brief",
	Short: "The weekly brief: last week in one read, and sending it on Mondays",
	Long: "Last week, Monday to Sunday in your account's time zone, against the week before: cost, revenue and\n" +
		"profit, the campaigns that made and lost the most, what needs a look, and the changes waiting for your\n" +
		"approval. `p202 brief show` prints it now. `p202 brief set --enabled 1` has it sent on Monday mornings,\n" +
		"to the channels `p202 alert get` shows as on.",
}

var briefShowCmd = &cobra.Command{
	Use:   "show",
	Short: "Print last week's brief",
	Long: "Prints your own account's brief as text; --json answers the figures behind it as well. It sends and\n" +
		"changes nothing.",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := rejectMultiProfile(cmd); err != nil {
			return err
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("reports/weekly-brief", nil)
		if err != nil {
			return withStatusHint(err, statusHint{http.StatusNotFound, "", "This server has no GET /reports/weekly-brief; upgrade it to Prosper202 1.9.84 or later."})
		}
		if jsonOutput || ndjsonOutput {
			return render(data)
		}
		var resp struct {
			Text string `json:"text"`
		}
		if err := json.Unmarshal(data, &resp); err != nil {
			return fmt.Errorf("parsing the weekly brief: %w", err)
		}
		if resp.Text == "" {
			return &CLIError{Category: "server", ExitCode: ExitServer,
				Message: "the server answered the weekly brief without its text",
				Hint:    "Run it again with --json to see the answer as sent."}
		}
		fmt.Fprint(cmd.OutOrStdout(), resp.Text)
		return nil
	},
}

var briefStatusCmd = &cobra.Command{
	Use:   "status",
	Short: "Whether the brief is sent, when, and where to",
	Long:  "problem says why the last one due was not sent.",
	Args:  cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		path, c, err := accountPath(cmd, "weekly-brief")
		if err != nil {
			return err
		}
		data, err := c.Get(path, nil)
		if err != nil {
			return withStatusHint(err, briefNotFound)
		}
		return render(data)
	},
}

var briefSetCmd = &cobra.Command{
	Use:   "set",
	Short: "Turn the Monday brief on or off",
	Long: "The first one goes out the next Monday from 6 AM in the account's time zone. Slack, Telegram and email\n" +
		"are turned on and off with `p202 alert set`.",
	Example: "  p202 brief set --enabled 1",
	Args:    cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		if !cmd.Flags().Changed("enabled") {
			return validationError("no setting given; pass --enabled 1 or --enabled 0").
				WithHint("%s", "`p202 brief status` shows the current setting.")
		}
		path, c, err := accountPath(cmd, "weekly-brief")
		if err != nil {
			return err
		}
		data, err := c.Put(path, map[string]interface{}{"enabled": enumValue(cmd, "enabled") == "1"})
		if err != nil {
			return withStatusHint(err, briefNotFound)
		}
		return render(data)
	},
}

func init() {
	for _, c := range []*cobra.Command{briefStatusCmd, briefSetCmd} {
		c.Flags().String("user_id", "", "Account whose brief this is (from `p202 user list`; default: the API key's own user)")
	}
	briefSetCmd.Flags().String("enabled", "", "1 sends the brief on Monday mornings, 0 does not")
	enumFlag(briefSetCmd, "enabled", newEnum(binaryValues))
	briefCmd.AddCommand(briefShowCmd, briefStatusCmd, briefSetCmd)
	rootCmd.AddCommand(briefCmd)
}
