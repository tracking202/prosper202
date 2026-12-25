package cmd

import (
	"encoding/json"
	"fmt"
	"net/http"
	"regexp"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// integrationKeyPattern is a connection's key (Prosper202\Integrations\Connections::parse()):
// a provider's id, postbacks, traffic-sources, or a kind and its number.
var integrationKeyPattern = regexp.MustCompile(`^[a-z][a-z0-9]{0,31}(-[a-z0-9]{1,20})?$`)

const integrationListHint = "`p202 integration list` shows each connection's key."

var integrationCmd = &cobra.Command{
	Use:   "integration",
	Short: "Every connection and how it is doing: list, get, test",
	Long: "Everything the account is connected to, in one list: the providers that notify this install,\n" +
		"postbacks and pixels, traffic sources, webhooks, destinations, ad accounts, apps and offer\n" +
		"networks. Each says whether it works, when its last event came or went, how many of its recent\n" +
		"ones failed, and whether its secret is stored (the secret itself is never shown). A role sees\n" +
		"the connections whose own pages it may open.",
}

func integrationArg(key string) error {
	if !integrationKeyPattern.MatchString(key) {
		return validationError("%q is not a connection's key, such as postbacks or webhook-3", key).WithHint("%s", integrationListHint)
	}
	return nil
}

func integrationError(err error) error {
	return withStatusHint(err,
		statusHint{http.StatusForbidden, "", "The key's role needs API Integrations or Setup, and its scopes integrations:read to look and integrations:write to test (destinations:write or ad-connections:write as well for one of those). `p202 whoami` shows both."},
		statusHint{http.StatusNotFound, "", integrationListHint},
		statusHint{http.StatusUnprocessableEntity, "key", "The message says why there is no test. `p202 integration get <key>` shows its newest events instead."})
}

// integrationRow is one connection as the table shows it.
type integrationRow struct {
	Key         string `json:"key"`
	Name        string `json:"name"`
	Status      string `json:"status"`
	LastEventAt *int64 `json:"last_event_at"`
	Failed      string `json:"failed"`
	Detail      string `json:"detail"`
}

var integrationListCmd = &cobra.Command{
	Use:   "list",
	Short: "Every connection with its status, last event and failures",
	Long: "Lists the connections. status is working, some_failed (the newest event failed, most before it did\n" +
		"not), failing, waiting (set up, nothing has come or gone yet), off, no_history (set up, no log is\n" +
		"kept) or not_set_up. failed counts the failures among its newest 100 events. --json adds the\n" +
		"direction, the secret's state, what its test sends, and where its log is. unread names a kind of\n" +
		"connection that could not be read: it is not a kind you have none of.",
	Example: "  p202 integration list\n  p202 integration list --json",
	Args:    cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("integrations", nil)
		if err != nil {
			return integrationError(err)
		}
		return renderIntegrations(data)
	},
}

// renderIntegrations draws a line per connection. JSON and NDJSON pass the answer through.
func renderIntegrations(data []byte) error {
	if jsonOutput || ndjsonOutput || quietOutput {
		return render(data)
	}
	var resp struct {
		Data []struct {
			integrationRow
			LastInAt  *int64 `json:"last_in_at"`
			LastOutAt *int64 `json:"last_out_at"`
			Recent    *struct {
				Tries  int `json:"tries"`
				Failed int `json:"failed"`
			} `json:"recent"`
		} `json:"data"`
		Unread []string `json:"unread"`
	}
	if err := json.Unmarshal(data, &resp); err != nil {
		return fmt.Errorf("reading the connections: %w", err)
	}
	rows := make([]integrationRow, 0, len(resp.Data))
	for _, c := range resp.Data {
		row := c.integrationRow
		row.LastEventAt = c.LastInAt
		if c.LastOutAt != nil && (row.LastEventAt == nil || *c.LastOutAt > *row.LastEventAt) {
			row.LastEventAt = c.LastOutAt
		}
		if c.Recent != nil {
			row.Failed = fmt.Sprintf("%d of %d", c.Recent.Failed, c.Recent.Tries)
		}
		rows = append(rows, row)
	}
	flat, err := json.Marshal(map[string]interface{}{"data": rows})
	if err != nil {
		return err
	}
	if err := render(flat); err != nil {
		return err
	}
	if !csvOutput {
		for _, kind := range resp.Unread {
			fmt.Printf("Not read just now, so not listed: %s connections. The server's error log says why.\n", kind)
		}
	}
	return nil
}

var integrationGetCmd = &cobra.Command{
	Use:   "get <key>",
	Short: "One connection: its health, URLs, secret's state and newest events",
	Long: "Shows one connection with its newest 10 events, each with why it failed, and the URLs its provider\n" +
		"is given. secret says whether one is stored and what it does, never the secret; previous_expires_at\n" +
		"is until when the one it replaced still works. log is where the whole log is read.",
	Example: "  p202 integration get postbacks --json\n  p202 integration get webhook-3 --json",
	Args:    cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := integrationArg(args[0]); err != nil {
			return err
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("integrations/"+args[0], nil)
		if err != nil {
			return integrationError(err)
		}
		return render(data)
	},
}

var integrationTestCmd = &cobra.Command{
	Use:   "test <key>",
	Short: "Walk a sample through a connection; records nothing",
	Long: "Walks a sample through one connection and says how each step went; no click, conversion or sale is\n" +
		"recorded. For a provider that notifies this install, and for postbacks, the sample is made and read\n" +
		"on the server and nothing is sent. For the others something is sent to the real address, once: a\n" +
		"webhook gets one webhook.test event, a destination a made-up conversion its platform does not\n" +
		"count, an ad account one read. sends says what, and `p202 integration get <key>` says it before you\n" +
		"test (test.sends). passed is false when a step failed; the command still ends with 0, since the test ran.",
	Example: "  p202 integration test postbacks\n  p202 integration test webhook-3 --json",
	Args:    cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := integrationArg(args[0]); err != nil {
			return err
		}
		if api.StagedMode() {
			return validationError("--staged cannot apply to `integration test`: it changes nothing to approve, and some tests send").
				WithHint("Run it without --staged.")
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Post("integrations/"+args[0]+"/test", nil)
		if err != nil {
			return integrationError(err)
		}
		return renderIntegrationTest(data)
	},
}

// renderIntegrationTest draws a line per step. JSON and NDJSON pass the answer through.
func renderIntegrationTest(data []byte) error {
	if jsonOutput || ndjsonOutput || quietOutput {
		return render(data)
	}
	var resp struct {
		Data struct {
			Name   string  `json:"name"`
			Sends  *string `json:"sends"`
			Passed bool    `json:"passed"`
			Steps  []struct {
				Step   string `json:"step"`
				OK     *bool  `json:"ok"`
				Detail string `json:"detail"`
			} `json:"steps"`
		} `json:"data"`
	}
	if err := json.Unmarshal(data, &resp); err != nil {
		return fmt.Errorf("reading the test's answer: %w", err)
	}
	rows := make([]map[string]string, 0, len(resp.Data.Steps))
	for _, s := range resp.Data.Steps {
		result := "not made"
		if s.OK != nil && *s.OK {
			result = "ok"
		} else if s.OK != nil {
			result = "failed"
		}
		rows = append(rows, map[string]string{"step": s.Step, "result": result, "detail": s.Detail})
	}
	flat, err := json.Marshal(map[string]interface{}{"data": rows})
	if err != nil {
		return err
	}
	if err := render(flat); err != nil {
		return err
	}
	if !csvOutput {
		verdict, sends := "did not pass", "This test sends nothing."
		if resp.Data.Passed {
			verdict = "passed"
		}
		if resp.Data.Sends != nil {
			sends = "This test sends " + *resp.Data.Sends + "."
		}
		fmt.Printf("%s: the test %s. %s\n", resp.Data.Name, verdict, sends)
	}
	return nil
}

func init() {
	integrationCmd.AddCommand(integrationListCmd, integrationGetCmd, integrationTestCmd)
	rootCmd.AddCommand(integrationCmd)
}
