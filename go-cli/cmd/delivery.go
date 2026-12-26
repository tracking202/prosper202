package cmd

import (
	"encoding/json"
	"fmt"
	"regexp"
	"strconv"
	"strings"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

var (
	deliveryChannels = []string{"webhook", "postback", "destination", "slack", "telegram", "export"}
	deliveryStatuses = []string{"pending", "delivered", "failed", "withheld", "cancelled"}
	// deliveryEndpointPattern names the channels --endpoint-id narrows.
	deliveryEndpointPattern = regexp.MustCompile(`^(webhook|destination|export)$`)
	deliveryCursor          = regexp.MustCompile(`^[a-z]+-[0-9]+(\.[a-z]+-[0-9]+)*$`)
	// deliveryChannelPattern is the MCP tool's rule for the channel argument.
	deliveryChannelPattern = regexp.MustCompile(`^(` + strings.Join(deliveryChannels, "|") + `)$`)
)

var deliveryCmd = &cobra.Command{
	Use:   "delivery",
	Short: "What was sent to webhooks, Slack, Telegram, traffic sources and destinations",
	Long: "Every event the account sends out, in one log: LTV webhooks (webhook), postbacks to traffic\n" +
		"sources (postback), conversions sent to ad platforms and GA4 (destination), Slack and Telegram notices\n" +
		"(slack, telegram) and attribution exports' files (export). Each is tried up to 21 times over about three days; one\n" +
		"that still fails stays in the log and can be replayed (a notice for 30 days).",
}

var deliveryListCmd = &cobra.Command{
	Use:   "list",
	Short: "Deliveries sent, waiting or failed, newest first, with the reason",
	Long: "Lists what was sent out, newest first: the channel, where it went (a webhook's or postback's\n" +
		"host, a destination's name), the event, its status, the tries made, the receiver's last answer,\n" +
		"when it first failed and when the next try is. --status failed lists what was given up on; a row with can_replay is\n" +
		"sent again by `p202 delivery replay <channel> <delivery_id>`. A role sees the channels its pages\n" +
		"show: webhooks, Slack and Telegram with API Integrations, exports with Attribution reports, the others\n" +
		"with Setup and campaign data (Setup › Outbound Log).",
	Example: "  p202 delivery list --status failed\n" +
		"  p202 delivery list --channel postback --limit 20",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		params := map[string]string{}
		for _, name := range []string{"channel", "status"} {
			if v, _ := cmd.Flags().GetString(name); v != "" {
				params[name] = v
			}
		}
		if v, _ := cmd.Flags().GetString("endpoint-id"); v != "" {
			if !positiveIDPattern.MatchString(v) {
				return validationError("--endpoint-id must be a positive integer, got %q", v).
					WithHint("It is a webhook's id (`p202 ltv webhooks list`), a destination's (`p202 destination list`) or an export's (`p202 attribution export list`).")
			}
			if !deliveryEndpointPattern.MatchString(params["channel"]) {
				return validationError("--endpoint-id needs --channel webhook, destination or export: the id is that channel's own").
					WithHint("For example `p202 delivery list --channel webhook --endpoint-id %s`.", v)
			}
			params["endpoint_id"] = v
		}
		if v, _ := cmd.Flags().GetString("limit"); v != "" {
			if n, err := strconv.Atoi(v); err != nil || n < 1 || n > 500 {
				return validationError("--limit must be a whole number from 1 to 500, got %q", v).
					WithHint("Omit --limit for the newest 50, or page with --before.")
			}
			params["limit"] = v
		}
		if v, _ := cmd.Flags().GetString("before"); v != "" {
			if !deliveryCursor.MatchString(v) {
				return validationError("--before must be a next_before value, got %q", v).
					WithHint("Pass the next_before of the previous page as it was answered (`p202 delivery list --json`).")
			}
			params["before"] = v
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("deliveries", params)
		if err != nil {
			return deliveryError(err)
		}
		return renderDeliveries(data)
	},
}

func deliveryError(err error) error {
	var apiErr *api.APIError
	if asAPIError(err, &apiErr) && apiErr.Status == 403 {
		return withHint(err, "Webhook, Slack and Telegram deliveries need a key of a role with API Integrations, exports one that views attribution reports; postbacks and destinations need Setup and campaign data. Use --channel for one the role may see.")
	}
	return err
}

// renderDeliveries draws one line per delivery. JSON and NDJSON pass the answer through.
func renderDeliveries(data []byte) error {
	if jsonOutput || ndjsonOutput || quietOutput {
		return render(data)
	}
	var resp struct {
		NextBefore *string `json:"next_before"`
	}
	if err := json.Unmarshal(data, &resp); err != nil {
		return fmt.Errorf("reading the delivery log: %w", err)
	}
	if err := render(data); err != nil {
		return err
	}
	if resp.NextBefore != nil && !csvOutput {
		fmt.Printf("Older deliveries: p202 delivery list --before %s\n", *resp.NextBefore)
	}
	return nil
}

var deliveryReplayCmd = &cobra.Command{
	Use:   "replay <channel> <delivery_id>",
	Short: "Send a failed delivery again",
	Long: "Puts a delivery that failed back in its queue, with all its tries, under the same id: a\n" +
		"receiver that already took it knows it as a repeat. It goes out within a minute or two. Only a\n" +
		"failed delivery is replayed; a second run answers that it is already waiting. A webhook that was\n" +
		"stopped is revived first (`p202 ltv webhooks revive`), a postback is not sent again once its\n" +
		"conversion was deleted or corrected, and an export sends the file it wrote, without running again.",
	Example: "  p202 delivery list --status failed\n" +
		"  p202 delivery replay postback 4812",
	Args: cobra.ExactArgs(2),
	RunE: func(cmd *cobra.Command, args []string) error {
		if !deliveryChannelPattern.MatchString(args[0]) {
			return validationError("the channel must be one of %s, got %q", strings.Join(deliveryChannels, ", "), args[0]).
				WithHint("`p202 delivery list --status failed` shows each delivery's channel and delivery_id.")
		}
		if !positiveIDPattern.MatchString(args[1]) {
			return validationError("the delivery_id must be a positive integer, got %q", args[1]).
				WithHint("`p202 delivery list --status failed` shows each delivery's channel and delivery_id.")
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Post("deliveries/"+args[0]+"/"+args[1]+"/replay", nil)
		if err != nil {
			var apiErr *api.APIError
			if asAPIError(err, &apiErr) {
				switch refusalStatus(apiErr) {
				case 404:
					return withHint(err, "%s", "The id belongs to one channel only. List both with `p202 delivery list --status failed`.")
				case 409:
					return withHint(err, "%s", "The message says why. A stopped webhook is brought back with `p202 ltv webhooks revive <id>`; `p202 delivery list` shows what the delivery is now.")
				}
			}
			return deliveryError(err)
		}
		return render(data)
	},
}

func init() {
	deliveryListCmd.Flags().String("channel", "", "Only this channel's deliveries: {values}")
	enumFlag(deliveryListCmd, "channel", newEnum(deliveryChannels))
	deliveryListCmd.Flags().String("endpoint-id", "", "Only one webhook's, destination's or export's (from `p202 ltv webhooks list`, `p202 destination list`, `p202 attribution export list`); with --channel")
	deliveryListCmd.Flags().String("status", "", "Only deliveries with this status: {values}")
	enumFlag(deliveryListCmd, "status", newEnum(deliveryStatuses))
	deliveryListCmd.Flags().String("limit", "", "How many to list, 1 to 500 (default 50)")
	deliveryListCmd.Flags().String("before", "", "Only deliveries older than the previous page (its next_before)")
	emptyHint(deliveryListCmd, "status", "Omit --status for every delivery.")
	deliveryCmd.AddCommand(deliveryListCmd, deliveryReplayCmd)
	rootCmd.AddCommand(deliveryCmd)
}
