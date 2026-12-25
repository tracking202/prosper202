package cmd

import (
	"strings"
	"unicode"
	"unicode/utf8"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

const ltvReferenceHint = "`p202 ltv references missing` lists the events without one; `p202 ltv references show <event_id>` shows the values to state."

var (
	ltvEventTypes   = []string{"purchase", "renewal", "one_time", "refund", "chargeback", "adjustment"}
	ltvEventSources = []string{"conversion", "subscription", "api", "import"}
)

// ltvReference reads a reference flag. The server refuses the same values;
// here the refusal names the flag.
func ltvReference(cmd *cobra.Command, flag string) (string, bool, error) {
	if !cmd.Flags().Changed(flag) {
		return "", false, nil
	}
	v, _ := cmd.Flags().GetString(flag)
	for _, prefix := range ltvReservedKeyPrefixes {
		if len(v) >= len(prefix) && strings.EqualFold(v[:len(prefix)], prefix) {
			return "", false, validationError("--%s %q starts with %q, which the server reserves for the events it records itself", flag, v, prefix).
				WithHint("Give the payment system's own id, e.g. a charge or invoice id.")
		}
	}
	if v == "" || strings.TrimSpace(v) != v || !utf8.ValidString(v) || utf8.RuneCountInString(v) > 255 || strings.IndexFunc(v, unicode.IsControl) >= 0 {
		return "", false, validationError("--%s must be 1 to 255 printable characters with no space at either end, got %q", flag, v).
			WithHint("Give the payment system's own id, e.g. a charge or invoice id.")
	}
	return v, true, nil
}

func ltvReferencesMissingRun(cmd *cobra.Command, _ []string) error {
	q := map[string]string{}
	for _, name := range []string{"after", "limit"} {
		if cmd.Flags().Changed(name) {
			n := cmd.Flags().Lookup(name).Value.String()
			if limit, _ := cmd.Flags().GetInt("limit"); name == "limit" && (limit < 1 || limit > 200) {
				return validationError("--limit must be 1 to 200, got %s", n).
					WithHint("Page on with --after <next_after>.")
			}
			q[name] = n
		}
	}
	if cmd.Flags().Changed("customer-id") {
		raw, _ := cmd.Flags().GetString("customer-id")
		id, err := ltvPathID(raw, "customer id", ltvCustomerListHint)
		if err != nil {
			return err
		}
		q["customer_id"] = id
	}
	if source := enumValue(cmd, "source"); source != "" {
		q["source"] = source
	}
	return ltvNotFound(ltvGetWith("ltv/revenue/missing-references", q, renderRevenue), ltvCustomerListHint)
}

func ltvReferencesShowRun(_ *cobra.Command, args []string) error {
	id, err := ltvPathID(args[0], "event id", ltvReferenceHint)
	if err != nil {
		return err
	}
	return ltvNotFound(ltvGetWith("ltv/revenue/"+id+"/references", nil, renderRevenue), ltvReferenceHint)
}

func ltvReferencesFillRun(cmd *cobra.Command, args []string) error {
	id, err := ltvPathID(args[0], "event id", ltvReferenceHint)
	if err != nil {
		return err
	}
	var absent []string
	for _, flag := range []string{"customer-id", "event-type", "amount", "currency", "occurred-at", "reason"} {
		if !cmd.Flags().Changed(flag) {
			absent = append(absent, "--"+flag)
		}
	}
	if len(absent) > 0 {
		return validationError("%s required: state the event as it is stored, so a changed one is refused", strings.Join(absent, ", ")).
			WithHint("`p202 ltv references show %s` shows the values.", id)
	}
	body := map[string]interface{}{"event_type": enumValue(cmd, "event-type")}
	for _, flag := range []string{"transaction-id", "external-ref"} {
		v, given, err := ltvReference(cmd, flag)
		if err != nil {
			return err
		}
		if given {
			body[strings.ReplaceAll(flag, "-", "_")] = v
		}
	}
	if len(body) == 1 {
		return validationError("give --transaction-id, --external-ref or both: the reference to fill").
			WithHint("`p202 ltv references show %s` lists what the event is missing.", id)
	}
	if body["customer_id"], _, err = ltvPositiveID(cmd, "customer-id", ltvCustomerListHint); err != nil {
		return err
	}
	if body["amount"], _, err = ltvDecimal(cmd, "amount", true); err != nil {
		return err
	}
	if body["occurred_at"], _, err = ltvUnixTime(cmd, "occurred-at"); err != nil {
		return err
	}
	currency, _ := cmd.Flags().GetString("currency")
	if !ltvCurrencyRegexp.MatchString(currency) {
		return validationError("--currency must be a three-letter code such as USD, got %q", currency).
			WithHint("`p202 ltv references show %s` shows the event's.", id)
	}
	body["currency"] = strings.ToUpper(currency)
	reason, _ := cmd.Flags().GetString("reason")
	if reason = strings.TrimSpace(reason); reason == "" || utf8.RuneCountInString(reason) > 255 {
		return validationError("--reason must be 1 to 255 characters").
			WithHint("It is kept with the repair: say where the id came from.")
	}
	body["reason"] = reason
	if cmd.Flags().Changed("idempotency-key") {
		// Compared with what is stored, so sent exactly as given.
		body["idempotency_key"], _ = cmd.Flags().GetString("idempotency-key")
	}
	var params map[string]string
	if dryRun, _ := cmd.Flags().GetBool("dry-run"); dryRun {
		params = map[string]string{"dry_run": "1"}
	}
	c, err := api.NewFromConfig()
	if err != nil {
		return err
	}
	data, err := c.PostUpdate("ltv/revenue/"+id+"/references", params, body)
	if err != nil {
		return ltvNotFound(ltvReferenceRefused(err, id), ltvReferenceHint)
	}
	return renderRevenue(data)
}

// ltvReferenceRefused points a 409 at the event as it stands now.
func ltvReferenceRefused(err error, id string) error {
	var apiErr *api.APIError
	if asAPIError(err, &apiErr) && refusalStatus(apiErr) == 409 {
		return withHint(err, "Nothing was written. Read the event again with `p202 ltv references show %s`; do not repeat the same request.", id)
	}
	return err
}

func init() {
	group := &cobra.Command{Use: "references", Short: "Find and fill payment ids missing from the revenue ledger"}
	missing := &cobra.Command{Use: "missing", Short: "List revenue events with no payment id", Args: cobra.NoArgs, RunE: ltvReferencesMissingRun}
	after, limit := ledgerNumber(0), ledgerNumber(50)
	missing.Flags().Var(&after, "after", "Last event ID on the previous page")
	missing.Flags().Var(&limit, "limit", "Events per page (1 to 200)")
	missing.Flags().String("customer-id", "", "Only this customer's events (`p202 ltv customers`)")
	missing.Flags().String("source", "", "Only events recorded this way")
	enumFlag(missing, "source", newEnum(ltvEventSources))
	show := &cobra.Command{Use: "show <event_id>", Short: "Show an event's payment ids and repairs", Args: cobra.ExactArgs(1), RunE: ltvReferencesShowRun}
	fill := &cobra.Command{
		Use: "fill <event_id>", Short: "Fill an event's empty payment id",
		Long: "Fills only a reference the event does not have, and only when the customer, invoice (idempotency key), type,\n" +
			"amount, currency and time given are the event's own. Amounts, totals, attribution and webhooks are untouched,\n" +
			"and running it again changes nothing. A reference already recorded is never replaced.",
		Example: "  p202 ltv references show 812\n" +
			"  p202 ltv references fill 812 --transaction-id pi_77 --customer-id 42 --idempotency-key INV-1001 \\\n" +
			"    --event-type purchase --amount 49.95 --currency USD --occurred-at 1764000000 \\\n" +
			"    --reason 'Id from the June payout export' --dry-run",
		Args: cobra.ExactArgs(1), RunE: ltvWrite(ltvReferencesFillRun),
	}
	fill.Flags().String("transaction-id", "", "The payment system's id for this event")
	fill.Flags().String("external-ref", "", "On a refund or chargeback, the transaction id of the refunded payment")
	fill.Flags().String("customer-id", "", withIDSource("customer_id", "The event's customer (required)"))
	fill.Flags().String("idempotency-key", "", "The event's idempotency key or invoice; required when it has one")
	fill.Flags().String("event-type", "", "The event's type (required)")
	enumFlag(fill, "event-type", newEnum(ltvEventTypes))
	fill.Flags().String("amount", "", "The event's amount as the ledger shows it, negative for a refund (required)")
	fill.Flags().String("currency", "", "The event's currency (required)")
	fill.Flags().String("occurred-at", "", "The event's time in unix seconds (required)")
	fill.Flags().String("reason", "", "Why, kept with the repair (required)")
	fill.Flags().Bool("dry-run", false, "Run every check and write nothing")
	group.AddCommand(missing, show, fill)
	ltvCmd.AddCommand(group)
}
