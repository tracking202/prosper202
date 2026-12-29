package cmd

import (
	"encoding/json"
	"fmt"
	"net/http"
	"regexp"
	"strconv"

	"github.com/spf13/cobra"
)

// The account's money-loss alerts (Personal settings › Money-loss alerts, and
// /users/{id}/alert-settings and /alerts). What needs attention now, alerts
// included, is `p202 attention`.

// alertCostCap is what AlertSettings::fromInput() reads as a daily cost cap.
var alertCostCap = regexp.MustCompile(`^[0-9]{1,7}(\.[0-9]{1,2})?$`)

var alertNotFound = statusHint{http.StatusNotFound, "", "Either --user-id names no user (`p202 user list`), or the server is older than Prosper202 1.9.82, which serves the alert routes."}

var alertSwitches = []string{"enabled", "notify_slack", "notify_telegram", "notify_email", "notify_webhook", "check_links", "open_offer_links", "switch_off_dead_rules"}

var alertCmd = &cobra.Command{
	Use:   "alert",
	Short: "Money-loss alerts: the settings, and the alerts raised",
	Long: "Alerts say when a steady campaign stops converting, a campaign spends past a daily cap with no\n" +
		"conversion, postback refusals jump, ad clicks lose their click ids, or an offer or landing page stops\n" +
		"working or goes somewhere new. They are on for every account and checked hourly by the cron job. `p202 attention list` shows what needs attention now, alerts\n" +
		"included, and dismisses it. Every command acts on your own account; --user-id names another you may\n" +
		"manage.",
}

var alertGetCmd = &cobra.Command{
	Use:   "get",
	Short: "Show the alert settings and where alerts go",
	Args:  cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		path, c, err := accountPath(cmd, "alert-settings")
		if err != nil {
			return err
		}
		data, err := c.Get(path, nil)
		if err != nil {
			return withStatusHint(err, alertNotFound)
		}
		return renderAlertSettings(data)
	},
}

var alertSetCmd = &cobra.Command{
	Use:   "set",
	Short: "Change when alerts are raised and where they are sent",
	Long:  "Changes only the settings given; the rest keep their values. Applies from the next hourly check.",
	Example: "  p202 alert set --daily-cost-cap 150\n" +
		"  p202 alert set --notify-slack 0 --gap-multiple 8\n" +
		"  p202 alert set --open-offer-links 1 --switch-off-dead-rules 1\n" +
		"  p202 alert set --enabled 0                       # no alerts at all",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		body := map[string]interface{}{}
		for _, f := range alertSwitches {
			if cmd.Flags().Changed(f) {
				body[f] = enumValue(cmd, f) == "1"
			}
		}
		for _, f := range []string{"gap_multiple", "min_conversions"} {
			if cmd.Flags().Changed(f) {
				n, _ := cmd.Flags().GetInt(f)
				body[f] = n
			}
		}
		if cmd.Flags().Changed("daily_cost_cap") {
			v, _ := cmd.Flags().GetString("daily_cost_cap")
			if !alertCostCap.MatchString(v) {
				return validationError("invalid --daily-cost-cap %q: an amount from 0 to 9999999.99 with at most two decimals; 0 is no cap", v).
					WithHint("Pass a plain number such as 150 or 99.50, with no currency sign.")
			}
			body["daily_cost_cap"] = json.Number(v)
		}
		if len(body) == 0 {
			return validationError("no settings given; pass at least one of --enabled, --notify-slack, --notify-telegram, --notify-email, --notify-webhook, --check-links, --open-offer-links, --switch-off-dead-rules, --gap-multiple, --min-conversions, --daily-cost-cap").
				WithHint("%s", "`p202 alert get` shows the current values.")
		}
		path, c, err := accountPath(cmd, "alert-settings")
		if err != nil {
			return err
		}
		data, err := c.Put(path, body)
		if err != nil {
			return withStatusHint(err, alertNotFound)
		}
		return renderAlertSettings(data)
	},
}

var alertListCmd = &cobra.Command{
	Use:   "list",
	Short: "List the alerts raised, and how each was sent",
	Long: "The latest seen first, dismissed ones included. active says whether the last hourly check still found\n" +
		"the problem; delivery whether a channel took the message (delivery_note says why one did not).",
	Example: "  p202 alert list --days 90 --limit 100",
	Args:    cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		params := map[string]string{}
		for _, f := range []string{"days", "limit"} {
			if cmd.Flags().Changed(f) {
				n, _ := cmd.Flags().GetInt(f)
				params[f] = strconv.Itoa(n)
			}
		}
		path, c, err := accountPath(cmd, "alerts")
		if err != nil {
			return err
		}
		data, err := c.Get(path, params)
		if err != nil {
			return withStatusHint(err, alertNotFound)
		}
		if err := render(data); err != nil {
			return err
		}
		var page struct {
			Truncated bool `json:"truncated"`
			Days      int  `json:"days"`
		}
		if err := json.Unmarshal(data, &page); err != nil {
			return fmt.Errorf("reading the alerts: %w", err)
		}
		if page.Truncated {
			noteForPeople(cmd, fmt.Sprintf("There are more alerts in these %d days: pass a larger --limit (up to 200).", page.Days))
		}
		return nil
	},
}

var alertLinksCmd = &cobra.Command{
	Use:   "links",
	Short: "List the links checked hourly, and which are down",
	Long: "The offers and landing pages visitors were sent to in the last 7 days, and the redirectors' own URLs, as\n" +
		"the last hourly check found them. status is ok, failing (failed once), down (failed twice) or unknown\n" +
		"(the site answered in a way it need not answer a visitor, or could not be asked). An offer's link is\n" +
		"opened only with `p202 alert set --open-offer-links 1`; until then its host is checked.",
	Example: "  p202 alert links --json | jq '.data[] | select(.status == \"down\")'",
	Args:    cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		path, c, err := accountPath(cmd, "watched-links")
		if err != nil {
			return err
		}
		data, err := c.Get(path, nil)
		if err != nil {
			return withStatusHint(err, statusHint{http.StatusNotFound, "", "Either --user-id names no user (`p202 user list`), or the server is older than Prosper202 1.9.84, which checks links."})
		}
		if err := render(data); err != nil {
			return err
		}
		var page struct {
			Links    []json.RawMessage `json:"data"`
			Checking bool              `json:"checking"`
			Rules    []struct {
				ID          json.Number `json:"rule_id"`
				Name        string      `json:"rule_name"`
				RotatorName string      `json:"rotator_name"`
			} `json:"rules_switched_off"`
		}
		if err := json.Unmarshal(data, &page); err != nil {
			return fmt.Errorf("reading the watched links: %w", err)
		}
		switch {
		case !page.Checking:
			noteForPeople(cmd, "Links are not being checked: turn it on with `p202 alert set --enabled 1 --check-links 1`.")
		case len(page.Links) == 0:
			noteForPeople(cmd, "No links yet: they are listed after the hourly cron job has checked the ones that got a click in the last 7 days.")
		}
		for _, r := range page.Rules {
			noteForPeople(cmd, fmt.Sprintf("Rule %s (#%s) of rotator %s is switched off until one of its links answers.", r.Name, r.ID, r.RotatorName))
		}
		return nil
	},
}

// renderAlertSettings shows the settings and where alerts go; --json,
// --ndjson, --csv and --quiet get the answer as the API gave it.
func renderAlertSettings(data []byte) error {
	if jsonOutput || ndjsonOutput || quietOutput || csvOutput {
		return render(data)
	}
	var answer struct {
		Data map[string]json.RawMessage `json:"data"`
	}
	if err := json.Unmarshal(data, &answer); err != nil {
		return fmt.Errorf("reading the alert settings: %w", err)
	}
	delete(answer.Data, "limits")
	encoded, err := json.Marshal(answer)
	if err != nil {
		return fmt.Errorf("encoding the alert settings: %w", err)
	}
	return render(encoded)
}

func init() {
	for _, c := range []*cobra.Command{alertGetCmd, alertSetCmd, alertListCmd, alertLinksCmd} {
		c.Flags().String("user_id", "", "Account whose alerts these are (from `p202 user list`; default: the API key's own user)")
	}
	for _, f := range []struct{ name, desc string }{
		{"enabled", "1 raises alerts, 0 raises none"},
		{"notify_slack", "1 sends alerts to the account's Slack webhook, 0 does not"},
		{"notify_telegram", "1 sends alerts to the account's Telegram chat, 0 does not"},
		{"notify_email", "1 emails alerts to the account's address, 0 does not"},
		{"notify_webhook", "1 sends alerts to subscribed webhooks, 0 does not"},
		{"check_links", "1 checks the offers and landing pages visitors are sent to every hour, 0 does not"},
		{"open_offer_links", "1 also opens each offer's link once a day, and hourly while it is down, which its network may count as a click; 0 only checks that its site answers"},
		{"switch_off_dead_rules", "1 switches a redirector's rule off while its links are down, so visitors go to the next rule or the default; 0 leaves rules alone"},
	} {
		alertSetCmd.Flags().String(f.name, "", f.desc)
		enumFlag(alertSetCmd, f.name, newEnum(binaryValues))
	}
	alertSetCmd.Flags().Int("gap_multiple", 0, "Alert when a campaign has gone this many times its usual gap without a conversion (2-20)")
	alertSetCmd.Flags().Int("min_conversions", 0, "Hours with a conversion in the last 7 days that make a campaign steady (3-1000)")
	alertSetCmd.Flags().String("daily_cost_cap", "", "Alert when a campaign's cost today reaches this with no conversion (0 is no cap)")
	alertListCmd.Flags().Int("days", 0, "Days back, by when the problem was last seen (1-90; default 30)")
	alertListCmd.Flags().Int("limit", 0, "Alerts to list (1-200; default 20)")

	alertCmd.AddCommand(alertGetCmd, alertSetCmd, alertListCmd, alertLinksCmd)
	rootCmd.AddCommand(alertCmd)
}
