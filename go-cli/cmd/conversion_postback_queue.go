package cmd

import (
	"encoding/json"
	"fmt"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

var conversionPostbackQueueCmd = &cobra.Command{
	Use:   "postback-queue",
	Short: "Postbacks answered and not recorded yet, and any that failed",
	Long: "Shows the network postbacks (pb.php, gpb.php) that were answered before their conversion was\n" +
		"recorded, on an account that asks for that (`p202 user prefs update <user_id>\n" +
		"--user-pref-fast-postbacks 1`): how many wait, since when, and the newest that used up their\n" +
		"tries, each with why. Normally none wait for more than a minute.",
	Example: "  p202 conversion postback-queue\n" +
		"  p202 conversion postback-queue retry",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("conversions/postback-queue", nil)
		if err != nil {
			return postbackQueueError(err)
		}
		return renderPostbackQueue(data)
	},
}

func postbackQueueError(err error) error {
	var apiErr *api.APIError
	if asAPIError(err, &apiErr) {
		switch apiErr.Status {
		case 403:
			return withHint(err, "The postback queue is part of Setup, and trying one again also needs Update. Use a key of a role with both.")
		case 404:
			return withHint(err, "`p202 conversion postback-queue` lists the receipt_id of each failed postback; without --receipt-id every failed one is tried again.")
		}
	}
	return err
}

func renderPostbackQueue(data []byte) error {
	if jsonOutput || ndjsonOutput || quietOutput {
		return render(data)
	}
	var resp struct {
		Data struct {
			Enabled         bool                     `json:"enabled"`
			Waiting         int                      `json:"waiting"`
			OldestWaitingAt *int64                   `json:"oldest_waiting_at"`
			Failed          int                      `json:"failed"`
			FailedReceipts  []map[string]interface{} `json:"failed_receipts"`
		} `json:"data"`
	}
	if err := json.Unmarshal(data, &resp); err != nil {
		return fmt.Errorf("reading the postback queue: %w", err)
	}
	summary, err := json.Marshal(map[string]interface{}{"data": map[string]interface{}{
		"enabled": resp.Data.Enabled, "waiting": resp.Data.Waiting,
		"oldest_waiting_at": resp.Data.OldestWaitingAt, "failed": resp.Data.Failed,
	}})
	if err != nil {
		return fmt.Errorf("encoding the postback queue: %w", err)
	}
	if !csvOutput {
		if err := render(summary); err != nil {
			return err
		}
		if len(resp.Data.FailedReceipts) == 0 {
			return nil
		}
	}
	failed, err := json.Marshal(map[string]interface{}{"data": resp.Data.FailedReceipts})
	if err != nil {
		return fmt.Errorf("encoding the failed postbacks: %w", err)
	}
	return render(failed)
}

var conversionPostbackQueueRetryCmd = &cobra.Command{
	Use:   "retry",
	Short: "Try the failed postbacks again",
	Long: "Gives every failed postback of the account its tries back, or the one --receipt-id names. The next\n" +
		"postback or the next cron run records them. One that is on file already is recognised, so this\n" +
		"never counts a sale twice. Needs a role that may open Setup and Update.",
	Example: "  p202 conversion postback-queue retry\n" +
		"  p202 conversion postback-queue retry --receipt-id 512",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		body := map[string]interface{}{}
		if cmd.Flags().Changed("receipt-id") {
			raw, _ := cmd.Flags().GetString("receipt-id")
			if !positiveIDPattern.MatchString(raw) {
				return validationError("--receipt-id must be a positive integer, got %q", raw).
					WithHint("`p202 conversion postback-queue` lists each failed postback's receipt_id; omit the flag to try them all.")
			}
			body["receipt_id"] = json.Number(raw)
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Post("conversions/postback-queue/retry", body)
		if err != nil {
			return postbackQueueError(err)
		}
		return render(data)
	},
}

func init() {
	conversionPostbackQueueRetryCmd.Flags().String("receipt-id", "", "Only this failed postback (from `p202 conversion postback-queue`; default: every failed one)")
	conversionPostbackQueueCmd.AddCommand(conversionPostbackQueueRetryCmd)
	conversionCmd.AddCommand(conversionPostbackQueueCmd)
}
