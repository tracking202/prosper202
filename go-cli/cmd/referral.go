package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"regexp"
	"strconv"
	"strings"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// Referral tokens, claims, receipts and the event ledger: /referral.

var referrerIDPattern = regexp.MustCompile(`^[0-9a-f]{12}$`)

var referralCmd = &cobra.Command{
	Use:   "referral",
	Short: "Referral tokens, signed claims, merchant receipts and the event ledger",
	Long: "Your install signs what it sends. A link that holds [[t202ref]] carries a referral token in place of\n" +
		"the bare click id; the ledger chains every click and conversion; a claim is a signed list of the\n" +
		"clicks you sent a merchant; a receipt is the merchant's signed word on an order.\n\n" +
		"  p202 referral settings\n" +
		"  p202 referral click 940418                  # its token, ledger record, receipts and conversions\n" +
		"  p202 referral claim create --merchant shop.example --aff-campaign-id 7 --time-from 2026-12-01 --time-to 2026-12-07\n" +
		"  p202 referral ledger verify                 # check the whole chain",
}

func hintReferralError(err error) error {
	var apiErr *api.APIError
	if !errors.As(err, &apiErr) {
		return err
	}
	switch apiErr.Status {
	case 403:
		return withHint(err, "The key needs the referral scope and its user access_to_campaign_data; the install's keys, ledger, witness and registry are an admin's to change.")
	case 404:
		if strings.HasPrefix(apiErr.Message, "No referrer") {
			return withHint(err, "Check the id against the token's first 12 characters, or ask the referrer to run `p202 referral register`.")
		}
		return withHint(err, "`p202 referral settings` shows whether this server has referral tokens (1.9.83 and later); a click gets its ledger record within minutes of the cron job running.")
	}
	return err
}

// referralGet is a command that reads path and prints it.
func referralGet(path string, params map[string]string) error {
	c, err := api.NewFromConfig()
	if err != nil {
		return err
	}
	data, err := c.Get(path, params)
	if err != nil {
		return hintReferralError(err)
	}
	return render(data)
}

func referralRead(use, short, long, path string) *cobra.Command {
	return &cobra.Command{Use: use, Short: short, Long: long, Args: cobra.NoArgs,
		RunE: func(cmd *cobra.Command, args []string) error { return referralGet(path, nil) }}
}

// referralSubid reads a click id or a referral token given as an argument.
func referralSubid(raw string) (string, error) {
	v := strings.ToLower(strings.TrimSpace(raw))
	if _, _, ok := splitReferralToken(v); ok || isClickID(v) {
		return v, nil
	}
	return "", validationError("%q is not a click id or a referral token", raw).
		WithHint("A click id is digits only; a token looks like 3f9a0c51d2e7-940418-8b1f6a02c94de57. `p202 click list` shows click ids.")
}

var referralSettingsCmd = referralRead("settings", "Token, ledger, witness and registry settings", "", "referral/settings")

var referralSettingsSetCmd = &cobra.Command{
	Use:   "set",
	Short: "Change the settings",
	Long: "--emit-token=true sends the token in [[subid]] on every link of your account; before you do, check\n" +
		"that your networks keep 40 characters. [[t202ref]] in one offer URL does the same for that link alone.\n" +
		"The other settings are the install's and need an admin.",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		body := map[string]interface{}{}
		for _, flag := range []string{"emit-token", "ledger-enabled", "registry-open"} {
			if cmd.Flags().Changed(flag) {
				v, _ := cmd.Flags().GetBool(flag)
				body[strings.ReplaceAll(flag, "-", "_")] = v
			}
		}
		for _, flag := range []string{"witness-url", "witness-public-key", "registry-url"} {
			if cmd.Flags().Changed(flag) {
				v, _ := cmd.Flags().GetString(flag)
				if strings.EqualFold(strings.TrimSpace(v), "none") {
					body[strings.ReplaceAll(flag, "-", "_")] = nil
				} else {
					body[strings.ReplaceAll(flag, "-", "_")] = v
				}
			}
		}
		if len(body) == 0 {
			return validationError("no settings given; pass at least one flag").WithHint("e.g. --emit-token=true, or --ledger-enabled=false.")
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Put("referral/settings", body)
		if err != nil {
			return hintReferralError(err)
		}
		return render(data)
	},
}

var referralKeyCmd = referralRead("key", "Published keys",
	"The key document a merchant checks your tokens and claims with; the public copy is at\n/.well-known/referral-keys/ on your tracking domain.", "referral/key")

var referralKeyRotateCmd = &cobra.Command{
	Use:   "rotate",
	Short: "Replace the signing key",
	Long: "Makes a new signing key and has the old one vouch for it, so your referrer id stays. With --revoke\n" +
		"the old key is marked as leaked: everything it signed stops counting, claims included.",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		revoke, _ := cmd.Flags().GetBool("revoke")
		if force, _ := cmd.Flags().GetBool("force"); !force {
			question := "Replace this install's signing key?"
			if revoke {
				question = "Replace this install's signing key and revoke the old one, with every claim it signed?"
			}
			ok, err := confirmAction(cmd, "%s", question)
			if err != nil {
				return err
			}
			if !ok {
				fmt.Fprintln(os.Stderr, "Cancelled.")
				return nil
			}
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Post("referral/key/rotate", map[string]interface{}{"revoke": revoke})
		if err != nil {
			return hintReferralError(err)
		}
		return render(data)
	},
}

var referralLedgerCmd = referralRead("ledger", "The event ledger's head", "", "referral/ledger")

var referralLedgerVerifyCmd = &cobra.Command{
	Use:   "verify",
	Short: "Check the whole chain",
	Long:  "Reads the whole ledger and reports each entry, record or signature that does not hold. Fails when there is one.",
	Args:  cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("referral/ledger/verify", nil)
		if err != nil {
			return hintReferralError(err)
		}
		var answer struct {
			Data struct {
				Intact   *bool             `json:"intact"`
				Problems []json.RawMessage `json:"problems"`
			} `json:"data"`
		}
		if err := json.Unmarshal(data, &answer); err != nil || answer.Data.Intact == nil {
			return fmt.Errorf("the server's answer does not say whether the ledger is intact")
		}
		if err := render(data); err != nil {
			return err
		}
		if !*answer.Data.Intact {
			return partialFailureError("the ledger does not hold: %d problem(s) found", len(answer.Data.Problems)).
				WithHint("Each problem names an entry. Compare it with a backup of 202_ledger_entries and 202_ledger_records; do not edit the ledger to make it pass.")
		}
		return nil
	},
}

var referralClickCmd = &cobra.Command{
	Use:   "click <click id or token>",
	Short: "A click's token and evidence",
	Long: "Its token, its ledger record with the nonce that opens it, and the evidence for it, strongest first:\n" +
		"merchant receipts, conversions, arrival acknowledgements.",
	Args: cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		subid, err := referralSubid(args[0])
		if err != nil {
			return err
		}
		return referralGet("referral/clicks/"+subid, nil)
	},
}

func referralLimit(cmd *cobra.Command, params map[string]string) error {
	if !cmd.Flags().Changed("limit") {
		return nil
	}
	v, _ := cmd.Flags().GetString("limit")
	n, err := strconv.Atoi(strings.TrimSpace(v))
	if err != nil || n < 1 || n > 500 {
		return validationError("--limit must be a whole number from 1 to 500, got %q", v)
	}
	params["limit"] = strconv.Itoa(n)
	return nil
}

var referralReceiptsCmd = &cobra.Command{
	Use:   "receipts",
	Short: "Merchant receipts",
	Args:  cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		params := map[string]string{}
		if cmd.Flags().Changed("click-id") {
			v, _ := cmd.Flags().GetString("click-id")
			subid, err := referralSubid(v)
			if err != nil {
				return err
			}
			params["click_id"] = subid
		}
		if cmd.Flags().Changed("kind") {
			params["kind"] = enumValue(cmd, "kind")
		}
		if err := referralLimit(cmd, params); err != nil {
			return err
		}
		return referralGet("referral/receipts", params)
	},
}

var referralClaimCmd = &cobra.Command{Use: "claim", Short: "Signed claims: the clicks you sent a merchant"}

var referralClaimListCmd = &cobra.Command{
	Use:   "list",
	Short: "List claims",
	Args:  cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		params := map[string]string{}
		if err := referralLimit(cmd, params); err != nil {
			return err
		}
		return referralGet("referral/claims", params)
	},
}

var referralClaimGetCmd = &cobra.Command{
	Use:   "get <id>",
	Short: "Get a claim",
	Args:  cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		id, err := validateID(args[0])
		if err != nil {
			return withHint(err, "`p202 referral claim list` shows the claim ids.")
		}
		return referralGet("referral/claims/"+id, nil)
	},
}

var referralClaimCreateCmd = &cobra.Command{
	Use:   "create",
	Short: "Sign the clicks sent to a merchant",
	Long: "Signs the clicks the campaigns sent in the period and keeps the claim. A claim is evidence for a\n" +
		"question about a missing sale, never a bill: it names clicks and their commitments, no address or cost.\n" +
		"Bot and filtered clicks are left out unless --include-excluded. At most 5,000 clicks a claim.",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		body := map[string]interface{}{}
		for _, flag := range []string{"merchant", "time-from", "time-to"} {
			v, _ := cmd.Flags().GetString(flag)
			if strings.TrimSpace(v) == "" {
				return validationError("--%s is required", flag).
					WithHint("e.g. --merchant shop.example --aff-campaign-id 7 --time-from 2026-12-01 --time-to 2026-12-07.")
			}
			body[strings.ReplaceAll(flag, "-", "_")] = strings.TrimSpace(v)
		}
		raw, _ := cmd.Flags().GetString("aff-campaign-id")
		ids := []int{}
		for _, part := range strings.Split(raw, ",") {
			n, err := strconv.Atoi(strings.TrimSpace(part))
			if err != nil || n < 1 {
				return validationError("--aff-campaign-id must list campaign ids, e.g. 7 or 7,9, got %q", raw).
					WithHint("The campaigns whose offer is this merchant's; `p202 campaign list` shows the ids.")
			}
			ids = append(ids, n)
		}
		body["campaign_ids"] = ids
		if all, _ := cmd.Flags().GetBool("include-excluded"); all {
			body["include_excluded"] = true
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		idemKey, _ := cmd.Flags().GetString("idempotency-key")
		data, err := c.PostIdempotent("referral/claims", body, idemKey)
		if err != nil {
			return hintReferralError(err)
		}
		return render(data)
	},
}

var referralResolveCmd = &cobra.Command{
	Use:   "resolve <referrer id>",
	Short: "Look a referrer up",
	Args:  cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		id := strings.ToLower(strings.TrimSpace(args[0]))
		if !referrerIDPattern.MatchString(id) {
			return validationError("%q is not a referrer id: 12 hex characters, the start of a referral token", args[0])
		}
		return referralGet("referral/resolve/"+id, nil)
	},
}

var referralRegisterCmd = &cobra.Command{
	Use:   "register",
	Short: "List your keys at the registry",
	Long:  "Signs a registration for your tracking domain and sends it to the registry in the settings (--registry-url), which reads your keys there and lists them. Run it again after a change of tracking domain.",
	Args:  cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Post("referral/register", map[string]interface{}{})
		if err != nil {
			return hintReferralError(err)
		}
		return render(data)
	},
}

func init() {
	f := referralSettingsSetCmd.Flags()
	f.Bool("emit-token", false, "Send the referral token in [[subid]] on your account's links")
	f.Bool("ledger-enabled", true, "Keep the event ledger")
	f.String("witness-url", "", "https URL the signed ledger head is sent to, or none; needs --witness-public-key")
	f.String("witness-public-key", "", "The witness's Ed25519 key in base64, or none")
	f.Bool("registry-open", false, "Serve a key registry that any install can list itself in")
	f.String("registry-url", "", "Registry to look referrers up in and register with, or none")

	referralKeyRotateCmd.Flags().Bool("revoke", false, "Mark the old key as leaked, so nothing it signed counts")
	referralKeyRotateCmd.Flags().BoolP("force", "f", false, "Skip confirmation prompt")

	referralReceiptsCmd.Flags().String("click-id", "", "Only this click (its id, from `p202 click list`, or its token)")
	referralReceiptsCmd.Flags().String("kind", "", "Only this kind")
	enumFlag(referralReceiptsCmd, "kind", newEnum([]string{"receipt", "ack"}, enumHint("ack: the merchant saw the token arrive.")))
	referralReceiptsCmd.Flags().String("limit", "", "Documents to answer (default 50, at most 500)")
	referralClaimListCmd.Flags().String("limit", "", "Claims to answer (default 50, at most 500)")

	c := referralClaimCreateCmd.Flags()
	c.String("merchant", "", "The merchant's domain, e.g. shop.example")
	c.String("time-from", "", "First day (YYYY-MM-DD in the account's timezone) or time")
	c.String("time-to", "", "Last day or time, at least 10 minutes ago")
	c.String("aff-campaign-id", "", "Campaigns (from `p202 campaign list`) whose clicks went to this merchant, comma-separated")
	c.Bool("include-excluded", false, "Include bot and filtered clicks, which are left out otherwise")
	registerIdempotencyKeyFlag(referralClaimCreateCmd)

	referralSettingsCmd.AddCommand(referralSettingsSetCmd)
	referralKeyCmd.AddCommand(referralKeyRotateCmd)
	referralLedgerCmd.AddCommand(referralLedgerVerifyCmd)
	referralClaimCmd.AddCommand(referralClaimListCmd, referralClaimGetCmd, referralClaimCreateCmd)
	referralCmd.AddCommand(referralSettingsCmd, referralKeyCmd, referralLedgerCmd, referralClickCmd, referralReceiptsCmd, referralClaimCmd,
		referralResolveCmd, referralRegisterCmd)
	rootCmd.AddCommand(referralCmd)
}
