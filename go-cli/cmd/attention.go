package cmd

import (
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"regexp"
	"sort"
	"strings"

	"p202/internal/api"
	"p202/internal/output"

	"github.com/spf13/cobra"
)

// What needs attention on the key's own account (GET /dashboard/attention):
// the alerts and notices Home shows and the losing campaigns, with dismiss.

// attentionItemID is the shape of an item's id (alert-12).
var attentionItemID = regexp.MustCompile(`^[a-z_]{1,40}-[0-9]{1,18}$`)

// attentionAnswer is what the list's lines and notes read.
type attentionAnswer struct {
	Data []struct {
		ID        string `json:"id"`
		Title     string `json:"title"`
		Message   string `json:"message"`
		Active    bool   `json:"active"`
		Page      string `json:"page"`
		PageLabel string `json:"page_label"`
		Dismissed bool   `json:"dismissed"`
	} `json:"data"`
	Signals map[string]struct {
		Status    string `json:"status"`
		Truncated bool   `json:"truncated"`
		Reason    string `json:"reason"`
	} `json:"signals"`
	Complete *bool `json:"complete"`
}

var attentionCmd = &cobra.Command{
	Use:   "attention",
	Short: "What needs attention: alerts, postback problems and losing campaigns",
	Long: "One list of your own account's money-loss alerts, conversion postbacks left unsent, postbacks accepted\n" +
		"or refused without your token, an old Google Ads feed still fetched, and the campaigns the waste\n" +
		"report is sure lose money. Dismissing hides an item here and on Home; it changes nothing else.",
}

var attentionListCmd = &cobra.Command{
	Use:   "list",
	Short: "Show what needs attention now",
	Long: "What is still going on first, then the alerts of the last 7 days that have ended. signals says what\n" +
		"became of each check, and complete whether all of them were read: an empty list means nothing needs\n" +
		"attention only when complete is true.",
	Example: "  p202 attention list\n  p202 attention list --include-dismissed --json",
	Args:    cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		params := map[string]string{}
		if all, _ := cmd.Flags().GetBool("include_dismissed"); all {
			params["include_dismissed"] = "1"
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("dashboard/attention", params)
		if err != nil {
			return withStatusHint(err, statusHint{http.StatusNotFound, "", "GET /dashboard/attention is served from Prosper202 1.9.82; upgrade the server."})
		}
		var answer attentionAnswer
		if err := json.Unmarshal(data, &answer); err != nil || answer.Complete == nil {
			if err == nil {
				err = fmt.Errorf("it does not say whether it is complete")
			}
			return &CLIError{Category: "server", ExitCode: ExitServer, Cause: err,
				Message: fmt.Sprintf("the attention list could not be read (%v)", err),
				Hint:    "The server answered something other than the list. Check it with `p202 system health`."}
		}
		if jsonOutput || ndjsonOutput || quietOutput || csvOutput || wideOutput || strings.TrimSpace(fieldsFlag) != "" {
			err = render(data)
		} else {
			err = printAttention(cmd.OutOrStdout(), answer)
		}
		if err != nil {
			return err
		}
		// --ndjson has no line for a check that was not read, so it is said on stderr there too.
		if notes := attentionNotes(answer); notes != "" && !jsonOutput {
			fmt.Fprintln(cmd.ErrOrStderr(), notes)
		}
		return nil
	},
}

var attentionDismissCmd = &cobra.Command{
	Use:   "dismiss <id>",
	Short: "Hide an item from the list and from Home",
	Long: "An alert stays hidden, with that campaign's earlier alerts of the same kind, until the next one.\n" +
		"Anything else is hidden for 7 days or until it happens anew. The problem itself is not changed.",
	Example: "  p202 attention dismiss alert-12",
	Args:    cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		return changeAttention(args[0], "dismiss")
	},
}

var attentionRestoreCmd = &cobra.Command{
	Use:     "restore <id>",
	Short:   "Show a dismissed item again",
	Long:    "`p202 attention list --include-dismissed` lists the dismissed ones and their ids.",
	Example: "  p202 attention restore alert-12",
	Args:    cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		return changeAttention(args[0], "restore")
	},
}

func changeAttention(id, act string) error {
	const listHint = "`p202 attention list --include-dismissed` shows the ids; one names nothing once its problem has ended."
	if !attentionItemID.MatchString(id) {
		return validationError("%q is not an item's id, such as alert-12 or losing_campaign-7", id).WithHint("%s", listHint)
	}
	c, err := api.NewFromConfig()
	if err != nil {
		return err
	}
	data, err := c.Post("dashboard/attention/"+url.PathEscape(id)+"/"+act, nil)
	if err != nil {
		return withStatusHint(err, statusHint{http.StatusNotFound, "", listHint})
	}
	return render(data)
}

func printAttention(w io.Writer, answer attentionAnswer) error {
	var out strings.Builder
	if len(answer.Data) == 0 && *answer.Complete {
		out.WriteString("Nothing needs attention.\n")
	}
	for i, item := range answer.Data {
		if i > 0 {
			out.WriteString("\n")
		}
		state := ""
		if !item.Active {
			state += "  (ended)"
		}
		if item.Dismissed {
			state += "  (dismissed)"
		}
		fmt.Fprintf(&out, "%s  %s%s\n  %s\n  %s: %s\n", output.TerminalText(item.ID),
			output.TerminalText(item.Title), state, output.TerminalText(item.Message), output.TerminalText(item.PageLabel), output.TerminalText(item.Page))
	}
	if _, err := io.WriteString(w, out.String()); err != nil {
		return fmt.Errorf("writing the list: %w", err)
	}
	return nil
}

// attentionNotes says which checks were not made and which list was cut, one line each.
func attentionNotes(answer attentionAnswer) string {
	names := make([]string, 0, len(answer.Signals))
	for name := range answer.Signals {
		names = append(names, name)
	}
	sort.Strings(names)
	var notes []string
	for _, name := range names {
		s := answer.Signals[name]
		if s.Status != "read" {
			notes = append(notes, fmt.Sprintf("Not checked: %s (%s). %s.", name, s.Status, strings.TrimSuffix(s.Reason, ".")))
		} else if s.Truncated {
			notes = append(notes, "There are more "+name+" than are listed.")
		}
	}
	return strings.Join(notes, "\n")
}

func init() {
	attentionListCmd.Flags().Bool("include_dismissed", false, "List what was dismissed too")
	attentionCmd.AddCommand(attentionListCmd, attentionDismissCmd, attentionRestoreCmd)
	rootCmd.AddCommand(attentionCmd)
}
