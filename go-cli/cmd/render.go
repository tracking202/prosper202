package cmd

import (
	"bytes"
	"encoding/json"
	"fmt"
	"os"
	"strings"

	"p202/internal/api"
	"p202/internal/output"

	"github.com/spf13/cobra"
)

// renderOpts builds output.Opts from the global output flags.
func renderOpts() output.Opts {
	opts := output.Opts{
		JSON:       jsonOutput,
		CSV:        csvOutput,
		Quiet:      quietOutput,
		NDJSON:     ndjsonOutput,
		Wide:       wideOutput,
		RawHeaders: rawHeaders,
		Compact:    compactJSON,
		NoAll:      activeCommandLacks("all"),
	}
	if strings.TrimSpace(fieldsFlag) != "" {
		for _, f := range strings.Split(fieldsFlag, ",") {
			if f = strings.TrimSpace(f); f != "" {
				opts.Fields = append(opts.Fields, f)
			}
		}
	}
	return opts
}

// activeCommandLacks reports whether the command that is running has no flag
// of that name; false when none is known to be running.
func activeCommandLacks(flag string) bool {
	path := strings.Fields(activeCommandPath)
	if flagRoot == nil || len(path) < 2 {
		return false
	}
	cmd, rest, err := flagRoot.Find(path[1:])
	return err == nil && len(rest) == 0 && cmd.Flags().Lookup(flag) == nil
}

// render writes an API payload using the global output flags, and refuses an
// empty one: printing nothing and exiting 0 reads as "no results" to a
// script. The refusal names the request whose answer it was, when the command
// sent one.
func render(data []byte) error {
	return renderWithKinds(data, nil)
}

// renderWithKinds is render for an answer with columns whose name does not say
// what they count (output.Opts.Kinds): a figure "in the metric's unit".
func renderWithKinds(data []byte, kinds map[string]output.Kind) error {
	if len(bytes.TrimSpace(data)) == 0 {
		return emptyAnswerError()
	}
	opts := renderOpts()
	opts.Kinds = kinds
	if err := output.RenderWith(data, opts); err != nil {
		return err
	}
	if jsonOutput || ndjsonOutput || quietOutput {
		return nil
	}
	for _, note := range []string{otherCurrenciesNote(data), unmatchedConversionsNote(data)} {
		if note != "" {
			fmt.Fprintln(os.Stderr, "Note: "+note)
		}
	}
	return nil
}

// noteTableMoney says, under a table a command drew from data in a shape of
// its own, what render says under data itself: the revenue its amounts leave out.
func noteTableMoney(cmd *cobra.Command, data, table []byte) {
	if quietOutput || bytes.Equal(data, table) {
		return
	}
	if note := otherCurrenciesNote(data); note != "" {
		noteForPeople(cmd, "Note: "+note)
	}
}

// inMetricUnit gives each of fields the kind of metric.
func inMetricUnit(metric string, fields ...string) map[string]output.Kind {
	kinds := make(map[string]output.Kind, len(fields))
	for _, f := range fields {
		kinds[f] = output.KindOf(metric)
	}
	return kinds
}

// unmatchedConversionsNote is what a table says under a summary whose window
// holds conversions the inbound log refused because they named no click here
// (`unmatched_conversions`, from 1.9.80). They have no campaign, so the count
// is the account's whatever the summary filters by. "" when there are none,
// when a campaign-data mask hid the count, or for any other answer.
func unmatchedConversionsNote(data []byte) string {
	var answer struct {
		Unmatched *struct {
			Conversions *json.Number `json:"conversions"`
			Complete    bool         `json:"complete"`
		} `json:"unmatched_conversions"`
	}
	if err := json.Unmarshal(data, &answer); err != nil || answer.Unmatched == nil || answer.Unmatched.Conversions == nil {
		return ""
	}
	n, err := answer.Unmatched.Conversions.Int64()
	if err != nil || n <= 0 {
		return ""
	}
	count := answer.Unmatched.Conversions.String()
	if !answer.Unmatched.Complete {
		count = "at least " + count
	}
	noun := "conversions"
	if n == 1 && answer.Unmatched.Complete {
		noun = "conversion"
	}
	return fmt.Sprintf("%s %s received in this period named no click here, so no report counts them (they have no campaign, so this is the account's count whatever the filters). `p202 conversion inbound-log --outcome refused` lists them with what to do about each.",
		count, noun)
}

// emptyAnswerError is render's refusal of an empty payload. An empty body is
// the server's failure (no success of the API sends one where a command
// prints its answer); a body that held nothing the command prints is too,
// read against what the command expects.
func emptyAnswerError() *CLIError {
	last, sent := api.LastAnswer()
	if !sent {
		return (&CLIError{
			Category: "server",
			Message:  "no output produced: the command had nothing to print and sent no request",
			ExitCode: ExitServer,
		}).WithHint("This is a fault in the CLI, not in your input: report the command line you ran.")
	}
	request := fmt.Sprintf("%s %s", last.Method, last.Path)
	if last.Bytes == 0 {
		return (&CLIError{
			Category: "server",
			Message:  fmt.Sprintf("no output produced: the server answered %s with HTTP %d and an empty body", request, last.Status),
			ExitCode: ExitServer,
		}).WithHint("The API sends a JSON body with every answer a command prints, so the request failed on the server: read its PHP error log for %s, and run `p202 system health`.", request)
	}
	return (&CLIError{
		Category: "server",
		Message:  fmt.Sprintf("no output produced: the server answered %s with HTTP %d and %d bytes, none of which this command prints", request, last.Status, last.Bytes),
		ExitCode: ExitServer,
	}).WithHint("The answer is not the shape this CLI expects: compare the server's version (`p202 system version`) with this CLI's (`p202 --version`), and run `p202 system health`.")
}

// otherCurrenciesNote is what a table says under an answer whose money is
// not all in one currency: the server lists, as `other_currencies`, the
// revenue of the period that its ledger recorded in another currency than
// the account's (`currency`), and since 1.9.80 the answer's totals leave it
// out. The attribution breakdown lists its own in its totals
// (creditsInOthersNote). "" for any other answer, and for one whose only
// sales in another currency were refunded in full. Under --json the list
// itself is there.
func otherCurrenciesNote(data []byte) string {
	var answer struct {
		Currency string `json:"currency"`
		Data     json.RawMessage
		Others   []struct {
			Currency    *string     `json:"currency"`
			Conversions json.Number `json:"conversions"`
			Amount      json.Number `json:"amount"`
		} `json:"other_currencies"`
	}
	var whole map[string]interface{}
	if json.Unmarshal(data, &answer) != nil || json.Unmarshal(data, &whole) != nil || !hasOtherMoney(whole[summaryOtherCurrenciesField]) {
		return creditsInOthersNote(data)
	}
	account := answer.Currency
	if account == "" {
		// The summary states its currency inside data.
		var inner struct {
			Currency string `json:"currency"`
		}
		if json.Unmarshal(answer.Data, &inner) == nil {
			account = inner.Currency
		}
	}
	if account == "" {
		account = "the account's currency"
	}
	parts := make([]string, 0, len(answer.Others))
	for _, o := range answer.Others {
		what := o.Amount.String() + " with no currency recorded"
		if o.Currency != nil && *o.Currency != "" {
			what = *o.Currency + " " + o.Amount.String()
		}
		parts = append(parts, what+" ("+conversionCount(o.Conversions.String())+")")
	}
	return fmt.Sprintf("not all revenue in this period is in %s. The account also recorded %s. Nothing converts them: a 1.9.80 server leaves them out of the figures, lists a row's own in its other_currencies and leaves its net, epc and roi empty (an older server adds them as recorded). `p202 conversion list` shows each conversion's own currency.",
		account, strings.Join(parts, ", "))
}

// conversionCount is a number of conversions as a sentence says it.
func conversionCount(n string) string {
	if n == "1" {
		return "1 conversion"
	}
	return n + " conversions"
}

// creditsInOthersNote is otherCurrenciesNote's for an attribution breakdown:
// its totals hold the credited revenue of each other currency, exact
// decimals as strings.
func creditsInOthersNote(data []byte) string {
	type credited struct {
		Currency    *string `json:"currency"`
		Conversions string  `json:"attributed_conversions"`
		Revenue     string  `json:"attributed_revenue"`
	}
	var answer struct {
		Totals struct {
			Currency string     `json:"currency"`
			Others   []credited `json:"other_currencies"`
			Compared []credited `json:"compare_other_currencies"`
		} `json:"totals"`
	}
	if err := json.Unmarshal(data, &answer); err != nil {
		return ""
	}
	// A sale refunded in full is listed at 0: its row's ROI is known.
	withMoney := func(list []credited) (out []credited) {
		for _, o := range list {
			if strings.Trim(o.Revenue, "-0.") != "" {
				out = append(out, o)
			}
		}
		return out
	}
	others := withMoney(answer.Totals.Others)
	if len(others) == 0 {
		others = withMoney(answer.Totals.Compared)
	}
	if len(others) == 0 {
		return ""
	}
	account := answer.Totals.Currency
	if account == "" {
		account = "the account's currency"
	}
	parts := make([]string, 0, len(others))
	for _, o := range others {
		what := output.TrimDecimal(o.Revenue) + " with no currency recorded"
		if o.Currency != nil && *o.Currency != "" {
			what = *o.Currency + " " + output.TrimDecimal(o.Revenue)
		}
		parts = append(parts, what+" ("+conversionCount(output.TrimDecimal(o.Conversions))+")")
	}
	return fmt.Sprintf("not all credited revenue is in %s. The models also credited %s. Nothing converts them: attributed_revenue leaves them out, a row lists its own in its other_currencies, and its roi is empty. `p202 conversion list` shows each conversion's own currency.",
		account, strings.Join(parts, ", "))
}
