package cmd

import (
	"bytes"
	"encoding/json"
	"p202/internal/api"
	"p202/internal/output"
	"regexp"
	"strconv"
	"strings"

	"github.com/spf13/cobra"
)

// Ledger filters also look up historical provider references outside the
// narrower alphabet permitted for newly reconciled payments.
var ledgerTransactionID = regexp.MustCompile(`^[\s\S]{1,255}$`)
var receiptKey = regexp.MustCompile("^[0-9a-f]{64}$")

// Keep an integer flag for MCP, but never interpret a padded page or
// batch size as octal. GetInt reads back the normalized decimal string.
type ledgerNumber int

func (v *ledgerNumber) String() string { return strconv.Itoa(int(*v)) }
func (v *ledgerNumber) Type() string   { return "int" }
func (v *ledgerNumber) Set(raw string) error {
	n, err := strconv.ParseUint(raw, 10, strconv.IntSize-1)
	if err != nil {
		return validationError("invalid ledger number").WithHint("Use nonnegative decimal digits for the cursor or limit.")
	}
	*v = ledgerNumber(n)
	return nil
}

func ledgerRun(cmd *cobra.Command, args []string) error {
	id, err := ltvPathID(args[0], "customer id", ltvCustomerListHint)
	if err != nil {
		return err
	}
	q := map[string]string{}
	for _, name := range []string{"after", "limit"} {
		if cmd.Flags().Changed(name) {
			n, _ := cmd.Flags().GetInt(name)
			if n < 0 || (name == "limit" && (n < 1 || n > 200)) {
				return validationError("invalid --%s", name).WithHint("Use a nonnegative cursor and 1 to 200 events.")
			}
			q[name] = strconv.Itoa(n)
		}
	}
	if cmd.Flags().Changed("transaction-id") {
		tx, _ := cmd.Flags().GetString("transaction-id")
		if strings.TrimSpace(tx) == "" || !ledgerTransactionID.MatchString(tx) {
			return validationError("invalid transaction id").WithHint("Give the exact nonblank transaction reference, up to 255 characters.")
		}
		q["transaction_id"] = tx
	}
	return ltvGetWith("ltv/customers/"+id+"/ledger", q, renderRevenue)
}

func reconcileRun(cmd *cobra.Command, _ []string) error {
	body := map[string]any{}
	if cmd.Name() != "preview" {
		batch, _ := cmd.Flags().GetString("batch")
		if !receiptKey.MatchString(batch) {
			return validationError("invalid --batch").WithHint("Use the full approved batch ID from ltv reconcile preview.")
		}
		if cmd.Name() == "receipt" {
			return ltvGetWith("ltv/revenue/receipts/"+batch, nil, renderRevenue)
		}
		body["batch_id"] = batch
		if cmd.Flags().Changed("limit") {
			n, _ := cmd.Flags().GetInt("limit")
			if n < 1 || n > 100 {
				return validationError("invalid --limit").WithHint("Commit 1 to 100 entries at a time.")
			}
			body["limit"] = n
		}
	}
	if cmd.Flags().Changed("export") || cmd.Flags().Changed("file") || cmd.Name() == "preview" {
		raw, _ := cmd.Flags().GetString("export")
		if cmd.Flags().Changed("file") {
			if cmd.Flags().Changed("export") {
				return validationError("choose --file or --export").WithHint("Use one version 1 export.")
			}
			file, _ := cmd.Flags().GetString("file")
			data, err := readLtvInput("--file", file)
			if err != nil {
				return err
			}
			raw = string(data)
		}
		var input struct {
			Version  int               `json:"version"`
			Profiles []json.RawMessage `json:"profiles"`
		}
		if json.Unmarshal([]byte(raw), &input) != nil || input.Version != 1 || len(input.Profiles) == 0 {
			return validationError("invalid reconciliation export").WithHint("Supply version 1 and a nonempty profiles array using --file or --export.")
		}
		body["export"] = json.RawMessage(raw)
	}
	c, err := api.NewFromConfig()
	if err != nil {
		return err
	}
	data, err := c.Post("ltv/revenue/reconcile/"+cmd.Name(), body)
	if err != nil {
		return err
	}
	return renderRevenue(data)
}

// Revenue responses carry BIGINT event IDs and continuation cursors.
// Keep integer tokens intact in every format, including compact MCP results.
// Each endpoint returns a single object under data, including for NDJSON.
func renderRevenue(data []byte) error {
	if len(bytes.TrimSpace(data)) == 0 {
		return render(data)
	}
	var doc map[string]any
	decoder := json.NewDecoder(bytes.NewReader(data))
	decoder.UseNumber()
	if !json.Valid(data) || decoder.Decode(&doc) != nil || doc["data"] == nil {
		return (&CLIError{Category: "server", ExitCode: ExitServer, Message: "invalid revenue response"}).WithHint("Check the server with `p202 system health` before retrying.")
	}
	if err := output.RenderExactObject(doc, renderOpts()); err != nil {
		return (&CLIError{Category: "server", ExitCode: ExitServer, Message: "could not display the revenue response: " + err.Error(), Cause: err}).WithHint("Check the saved receipt before repeating a write. Verify the server response and output destination.")
	}
	return nil
}

func init() {
	ledger := &cobra.Command{Use: "ledger <customer_id>", Short: "Page a customer ledger or find an exact transaction", Args: cobra.ExactArgs(1), RunE: ledgerRun}
	after, pageSize, batchSize := ledgerNumber(0), ledgerNumber(50), ledgerNumber(50)
	ledger.Flags().Var(&after, "after", "Last event ID on the previous page")
	ledger.Flags().Var(&pageSize, "limit", "Events per page (1 to 200)")
	ledger.Flags().String("transaction-id", "", "Exact source transaction ID")
	group := &cobra.Command{Use: "reconcile", Short: "Review and resume historical revenue imports"}
	preview := &cobra.Command{Use: "preview", Short: "Check an export without writing", Args: cobra.NoArgs, RunE: reconcileRun}
	apply := &cobra.Command{Use: "apply", Short: "Commit or resume a reviewed batch", Args: cobra.NoArgs, RunE: ltvWrite(reconcileRun)}
	receipt := &cobra.Command{Use: "receipt", Short: "Recover a committed batch receipt", Args: cobra.NoArgs, RunE: reconcileRun}
	for _, c := range []*cobra.Command{preview, apply} {
		c.Flags().String("export", "", "Version 1 billing export JSON, required until first acceptance")
		c.Flags().String("file", "", "Read export JSON from a file or - for stdin")
	}
	for _, c := range []*cobra.Command{apply, receipt} {
		c.Flags().String("batch", "", "Batch ID from the preview")
	}
	apply.Flags().Var(&batchSize, "limit", "Rows per commit (1 to 100)")
	group.AddCommand(preview, apply, receipt)
	ltvCmd.AddCommand(ledger, group)
}
