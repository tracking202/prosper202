package cmd

import (
	"encoding/json"
	"errors"
	"regexp"
	"strings"

	"github.com/spf13/cobra"

	"p202/internal/api"
)

// splitTestStateRe is the form of send_to_winner.state.
var splitTestStateRe = regexp.MustCompile(`^[0-9a-f]{64}$`)

const sendToWinnerLong = "Once a split test's result is certain (the split-test verdict is winner or control, at 95%), this\n" +
	"sets the winner's weight to 100 and every other version's to 0. Nothing is removed: the answer lists\n" +
	"each weight as it was (from), and setting those again brings the weights back. The results count from\n" +
	"each change on, so the ones so far do not come back with them.\n\n" +
	"The server works the result out again and changes nothing when it is no longer certain, when another\n" +
	"version wins or earns more, or when the split was edited since it was read. --winner names the version\n" +
	"you expect to win. --state is send_to_winner.state from the split-test answer you decided on; without\n" +
	"it the test is read now. --dry-run says what the weights would become and changes nothing.\n\n" +
	"The certainty is about the conversion rate. Profit per visitor is shown and never called certain.\n" +
	"Needs a key that may write the setup and read reports."

// addSendToWinnerFlags registers what both send-to-winner commands take.
func addSendToWinnerFlags(cmd *cobra.Command, winner string) {
	cmd.Flags().String("winner", "", winner)
	cmd.Flags().String("state", "", "send_to_winner.state of the split-test answer you decided on (default: read now)")
	cmd.Flags().Bool("dry-run", false, "Show the weights it would set, and change nothing")
}

// sendToWinner posts the winner of the test at path, reading the split's
// state first when none is given. read names the command that reads the test,
// and notFound is told whether the 404 answered the read (GET) or the write (POST).
func sendToWinner(cmd *cobra.Command, path, read string, winner interface{}, notFound func(c *api.Client, err error, method, sub string) error) error {
	state, _ := cmd.Flags().GetString("state")
	if state != "" && !splitTestStateRe.MatchString(state) {
		return validationError("--state %q is not a split's state (64 characters, 0-9 and a-f)", state).
			WithHint("Copy data.send_to_winner.state from `p202 %s --json`, or leave --state out to read it now.", read)
	}
	body := map[string]interface{}{"winner": winner}
	query := map[string]string{}
	if f := cmd.Flags().Lookup("time_from"); f != nil && f.Value.String() != "" {
		body["time_from"] = f.Value.String()
		query["time_from"] = f.Value.String()
	}
	c, err := api.NewFromConfig()
	if err != nil {
		return err
	}
	reason := ""
	if state == "" {
		data, err := c.Get(path, query)
		if err != nil {
			return notFound(c, err, "GET", "")
		}
		var answer struct {
			Data struct {
				SendToWinner struct {
					State      string `json:"state"`
					ReasonCode string `json:"reason_code"`
				} `json:"send_to_winner"`
			} `json:"data"`
		}
		if err := json.Unmarshal(data, &answer); err != nil || answer.Data.SendToWinner.State == "" {
			return validationError("this server's split test does not say who would be sent where").
				WithHint("Upgrade it to 1.9.82 or later, or set the weights yourself.")
		}
		state = answer.Data.SendToWinner.State
		reason = answer.Data.SendToWinner.ReasonCode
	}
	body["state"] = state
	params := map[string]string{}
	if dryRun, _ := cmd.Flags().GetBool("dry-run"); dryRun {
		params["dry_run"] = "1"
	}
	data, err := c.PostUpdate(path+"/winner", params, body)
	if err != nil {
		var apiErr *api.APIError
		switch {
		case errors.As(err, &apiErr) && refusalStatus(apiErr) == 409 && reason == "split_time_unknown":
			return withHint(err, "Run it again with --time-from YYYY-MM-DD, the day after the rule's last change to a weight, a destination, a criterion or its switch.")
		case errors.As(err, &apiErr) && refusalStatus(apiErr) == 409 && reason == "split_not_steady":
			return withHint(err, "Run it again with --time-from set to the day the message names, if it names one.")
		case errors.As(err, &apiErr) && refusalStatus(apiErr) == 409:
			return withHint(err, "Run `p202 %s` to see where the test stands now, then decide again.", read)
		case errors.As(err, &apiErr) && apiErr.Status == 404:
			return notFound(c, err, "POST", "/winner")
		}
		return err
	}
	return render(data)
}

func newLandingPageSendToWinnerCmd(entity crudEntity) *cobra.Command {
	cmd := &cobra.Command{
		Use:   "send-to-winner <id>",
		Short: "End a landing page's split test: show every visitor the variant that won",
		Long:  sendToWinnerLong + "\n\nWrites POST /landing-pages/{id}/split-test/winner.",
		Example: "  p202 landing-page split-test 12\n" +
			"  p202 landing-page send-to-winner 12 --winner headline-b --dry-run\n" +
			"  p202 landing-page send-to-winner 12 --winner headline-b",
		Args: cobra.ExactArgs(1),
		RunE: func(cmd *cobra.Command, args []string) error {
			id, err := validateID(args[0])
			if err != nil {
				return withHint(err, "Pass the landing page's id from `p202 landing-page list`.")
			}
			read := "landing-page split-test " + id
			winner, _ := cmd.Flags().GetString("winner")
			if strings.TrimSpace(winner) == "" {
				return validationError("required flag --winner is missing").
					WithHint("Pass the name of the variant that won; `p202 %s` says which.", read)
			}
			return sendToWinner(cmd, "landing-pages/"+id+"/split-test", read, winner, func(c *api.Client, err error, method, sub string) error {
				return landingPageTestNotFound(err, c, entity, id, "split-test", method+" /landing-pages/{id}/split-test"+sub)
			})
		},
	}
	addSendToWinnerFlags(cmd, "The variant that won, by name (required)")
	return cmd
}

var rotatorSendToWinnerCmd = &cobra.Command{
	Use:   "send-to-winner <rotator_id> <rule_id>",
	Short: "End a rotator rule's split test: send every visitor to the destination that won",
	Long: sendToWinnerLong + "\n\n--time-from counts the test from a later day, and is needed for a rule last changed before 1.9.82\n" +
		"(split_set_at is null); give the same one the test was read with. Writes POST /rotators/{id}/rules/{ruleId}/split-test/winner.",
	Example: "  p202 rotator split-test 3 7\n" +
		"  p202 rotator send-to-winner 3 7 --winner 41 --dry-run\n" +
		"  p202 rotator send-to-winner 3 7 --winner 41",
	Args: cobra.ExactArgs(2),
	RunE: func(cmd *cobra.Command, args []string) error {
		id, err := validateID(args[0])
		if err != nil {
			return withHint(err, "Pass the rotator's id from `p202 rotator list`.")
		}
		rule, err := validateID(args[1])
		if err != nil {
			return withHint(err, "Pass the rule's id from `p202 rotator get %s`.", id)
		}
		read := "rotator split-test " + id + " " + rule
		raw, _ := cmd.Flags().GetString("winner")
		if raw == "" {
			return validationError("required flag --winner is missing").
				WithHint("Pass the id of the destination that won: send_to_winner.winner_id of `p202 %s --json`.", read)
		}
		winner, err := validateID(raw)
		if err != nil {
			return withHint(err, "--winner takes a destination's id: send_to_winner.winner_id of `p202 %s --json`.", read)
		}
		return sendToWinner(cmd, "rotators/"+id+"/rules/"+rule+"/split-test", read, json.Number(winner), func(_ *api.Client, err error, method, sub string) error {
			return rotatorTestNotFound(err, id, rule, method+" /rotators/{id}/rules/{ruleId}/split-test"+sub)
		})
	},
}

func init() {
	addSendToWinnerFlags(rotatorSendToWinnerCmd, "The destination that won, by id (required)")
	rotatorSendToWinnerCmd.Flags().String("time_from", "", "Count the test from here: the time_from it was read with (default all time)")
	rotatorCmd.AddCommand(rotatorSendToWinnerCmd)
}
