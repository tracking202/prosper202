package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"strconv"
	"strings"

	"p202/internal/api"

	"github.com/spf13/cobra"
)

// The agent journal: what an agent proposed, changed and tried, kept on the
// install so the next session can read it. /reports/journal on the server.

const journalEndpoint = "reports/journal"

// Prosper202\Agent\Journal::STATUSES.
var journalKinds = []string{"proposal", "applied_change", "experiment", "note"}
var journalStatuses = []string{"proposed", "accepted", "rejected", "withdrawn", "applied", "reverted", "running", "completed", "stopped", "noted"}
var journalRevenueStates = []string{"provisional", "confirmed"}

// journalText are the flags sent as they are written, by body field.
var journalText = map[string]string{
	"title": "title", "body": "body", "agent": "agent", "subject-type": "subject_type", "subject-ref": "subject_ref",
	"hypothesis": "hypothesis", "metric": "metric", "expected": "expected", "outcome": "outcome", "currency": "currency",
	"occurred-at": "occurred_at",
}

var journalNullable = []string{"subject-type", "subject-ref", "related-id", "hypothesis", "metric", "expected", "horizon-days", "outcome", "revenue"}

var journalCmd = &cobra.Command{
	Use:   "journal",
	Short: "Agent journal: proposals, changes and experiments",
	Long: "What an agent proposed, changed and tried on this account, kept on your install and read back\n" +
		"by status, date and keyword. Revenue is provisional when it is written; it can be confirmed\n" +
		"from 30 days after the entry's date, once refunds have had time to arrive.\n\n" +
		"  p202 journal list --status proposed\n" +
		"  p202 journal list --query \"budget lisbon\" --time-from 2026-12-01\n" +
		"  p202 journal create --kind experiment --title \"Shorter headline\" --hypothesis \"It lifts click-through\" \\\n" +
		"    --metric ctr --expected +10% --horizon-days 14\n" +
		"  p202 journal update 12 --status completed --outcome \"CTR up 8%\" --revenue 420 --currency USD\n" +
		"  p202 journal list --confirm-due                              # revenue that is due to be confirmed",
}

func journalWhole(cmd *cobra.Command, flag string, most int) (int, error) {
	v, _ := cmd.Flags().GetString(flag)
	n, err := strconv.Atoi(strings.TrimSpace(v))
	if err != nil || n < 1 || n > most {
		return 0, validationError("--%s must be a whole number from 1 to %d, got %q", flag, most, v)
	}
	return n, nil
}

// journalBody is the fields the flags set.
func journalBody(cmd *cobra.Command) (map[string]interface{}, error) {
	changed := cmd.Flags().Changed
	body := map[string]interface{}{}
	for flag, field := range journalText {
		if changed(flag) {
			body[field], _ = cmd.Flags().GetString(flag)
		}
	}
	for flag, field := range map[string]string{"status": "status", "revenue-state": "revenue_state"} {
		if changed(flag) {
			body[field] = enumValue(cmd, flag)
		}
	}
	if changed("tags") {
		tags, _ := cmd.Flags().GetStringSlice("tags")
		body["tags"] = append([]string{}, tags...)
	}
	for flag, most := range map[string]int{"horizon-days": 365, "related-id": 4294967295} {
		if changed(flag) {
			n, err := journalWhole(cmd, flag, most)
			if err != nil {
				return nil, err
			}
			body[strings.ReplaceAll(flag, "-", "_")] = n
		}
	}
	if changed("revenue") {
		v, _ := cmd.Flags().GetString("revenue")
		if !reviewNumber.MatchString(strings.TrimPrefix(v, "-")) {
			return nil, validationError("--revenue must be a number, e.g. 420 or -12.50, got %q", v)
		}
		body["revenue"] = json.Number(v)
	}
	if cmd.Flags().Lookup("clear") != nil && changed("clear") {
		clears, _ := cmd.Flags().GetStringSlice("clear")
		for _, name := range clears {
			flag := strings.ReplaceAll(strings.TrimSpace(name), "_", "-")
			if !containsString(journalNullable, flag) {
				return nil, validationError("--clear %q is not a field that can be empty: use one of %s", name, strings.Join(journalNullable, ", "))
			}
			field := strings.ReplaceAll(flag, "-", "_")
			if _, set := body[field]; set {
				return nil, validationError("--clear %s and --%s contradict each other", name, flag)
			}
			body[field] = nil
		}
	}
	return body, nil
}

func hintJournalError(err error) error {
	var apiErr *api.APIError
	if !errors.As(err, &apiErr) {
		return err
	}
	switch apiErr.Status {
	case 404:
		return withHint(err, "`p202 journal list` shows the entries. A server from before 1.9.83 has no journal.")
	case 403:
		return withHint(err, "The journal is under the reports scope, and the key's user needs the access_to_campaign_data permission.")
	case 422:
		if _, ok := apiErr.FieldErrors["revenue_state"]; ok {
			return withHint(err, "Leave the revenue provisional; `p202 journal list --confirm-due` lists entries once they can be confirmed.")
		}
	}
	return err
}

func journalID(raw string) (string, error) {
	id, err := validateID(raw)
	if err != nil {
		return "", withHint(err, "`p202 journal list` shows the entry ids.")
	}
	return id, nil
}

var journalListCmd = &cobra.Command{
	Use:   "list",
	Short: "Find entries",
	Long:  "Entries, the latest first. Filters combine; --query finds entries that hold every word given.",
	Args:  cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		params := map[string]string{}
		for flag, param := range map[string]string{"query": "q", "tag": "tag", "subject-type": "subject_type", "subject-ref": "subject_ref",
			"agent": "agent", "time-from": "time_from", "time-to": "time_to"} {
			if cmd.Flags().Changed(flag) {
				params[param], _ = cmd.Flags().GetString(flag)
			}
		}
		for flag, param := range map[string]string{"kind": "kind", "status": "status", "revenue-state": "revenue_state"} {
			if cmd.Flags().Changed(flag) {
				params[param] = enumValue(cmd, flag)
			}
		}
		if due, _ := cmd.Flags().GetBool("confirm-due"); due {
			params["confirm_due"] = "1"
		}
		if cmd.Flags().Changed("limit") {
			n, err := journalWhole(cmd, "limit", 500)
			if err != nil {
				return err
			}
			params["limit"] = strconv.Itoa(n)
		}
		if cmd.Flags().Changed("offset") {
			v, _ := cmd.Flags().GetString("offset")
			n, err := strconv.Atoi(strings.TrimSpace(v))
			if err != nil || n < 0 {
				return validationError("--offset must be a whole number, 0 or more, got %q", v)
			}
			params["offset"] = strconv.Itoa(n)
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get(journalEndpoint, params)
		if err != nil {
			return hintJournalError(err)
		}
		return render(data)
	},
}

var journalGetCmd = &cobra.Command{
	Use:   "get <id>",
	Short: "Get an entry",
	Args:  cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		id, err := journalID(args[0])
		if err != nil {
			return err
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get(journalEndpoint+"/"+id, nil)
		if err != nil {
			return hintJournalError(err)
		}
		return render(data)
	},
}

var journalCreateCmd = &cobra.Command{
	Use:   "create",
	Short: "Write an entry",
	Long: "Writes a proposal, an applied change, an experiment or a note. An experiment needs --hypothesis,\n" +
		"--metric, --expected and --horizon-days, so what was expected is on record before the result is.",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		body, err := journalBody(cmd)
		if err != nil {
			return err
		}
		if !cmd.Flags().Changed("kind") {
			return validationError("--kind is required: one of %s", strings.Join(journalKinds, ", "))
		}
		body["kind"] = enumValue(cmd, "kind")
		if _, ok := body["title"]; !ok {
			return validationError("--title is required").WithHint("One line that says what this is; the detail goes in --body.")
		}
		if body["kind"] == "experiment" {
			for _, flag := range []string{"hypothesis", "metric", "expected", "horizon-days"} {
				if !cmd.Flags().Changed(flag) {
					return validationError("an experiment needs --%s", flag).
						WithHint("Give --hypothesis, --metric, --expected and --horizon-days before it runs, or write a --kind note.")
				}
			}
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		idemKey, _ := cmd.Flags().GetString("idempotency-key")
		data, err := c.PostIdempotent(journalEndpoint, body, idemKey)
		if err != nil {
			return hintJournalError(err)
		}
		return render(data)
	},
}

var journalUpdateCmd = &cobra.Command{
	Use:   "update <id>",
	Short: "Change an entry",
	Long:  "Changes the fields given and leaves the rest. --clear empties one, e.g. --clear revenue.",
	Args:  cobra.ExactArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		id, err := journalID(args[0])
		if err != nil {
			return err
		}
		body, err := journalBody(cmd)
		if err != nil {
			return err
		}
		if len(body) == 0 {
			return validationError("no fields specified; pass at least one flag to update").
				WithHint("e.g. --status completed --outcome \"CTR up 8%%\".")
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Put(journalEndpoint+"/"+id, body)
		if err != nil {
			return hintJournalError(err)
		}
		return render(data)
	},
}

var journalDeleteCmd = &cobra.Command{
	Use:   "delete [id]",
	Short: "Delete an entry",
	Args:  cobra.MaximumNArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		return runBulkOrSingleDelete(cmd, cmd.Flags().Args(), deleteSpec{
			endpoint: journalEndpoint,
			noun:     "journal entry",
			plural:   "journal entries",
		})
	},
}

var journalExportCmd = &cobra.Command{
	Use:   "export",
	Short: "The whole journal as JSON",
	Long: "Reads every entry, oldest first, and writes one JSON document to stdout or --output, to keep a\n" +
		"copy or carry the journal elsewhere.",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		path, _ := cmd.Flags().GetString("output")
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		if err := c.BindTaskReads(); err != nil {
			return err
		}
		entries := []json.RawMessage{}
		after := int64(0)
		for {
			data, err := c.Get(journalEndpoint+"/export", map[string]string{"after_id": strconv.FormatInt(after, 10)})
			if err != nil {
				return hintJournalError(err)
			}
			var page struct {
				Data   []json.RawMessage `json:"data"`
				Export struct {
					Next *int64 `json:"next_after_id"`
				} `json:"export"`
			}
			if err := json.Unmarshal(data, &page); err != nil {
				return fmt.Errorf("reading the journal: %w", err)
			}
			entries = append(entries, page.Data...)
			if page.Export.Next == nil {
				break
			}
			if *page.Export.Next <= after {
				return fmt.Errorf("the server answered the same page of the journal twice; nothing was written")
			}
			after = *page.Export.Next
		}
		out, err := json.MarshalIndent(map[string]interface{}{"format": "prosper202-agent-journal", "version": 1, "entries": entries}, "", "  ")
		if err != nil {
			return fmt.Errorf("writing the journal: %w", err)
		}
		if path == "" {
			_, err = os.Stdout.Write(append(out, '\n'))
			return err
		}
		if err := os.WriteFile(path, append(out, '\n'), 0o600); err != nil {
			return validationError("could not write %s: %v", path, err).WithHint("Pass a path you can write with --output, or leave it out for stdout.")
		}
		fmt.Fprintf(os.Stderr, "%d entries written to %s.\n", len(entries), path)
		return nil
	},
}

func registerJournalFieldFlags(cmd *cobra.Command) {
	f := cmd.Flags()
	f.String("status", "", "Status; each kind has its own")
	enumFlag(cmd, "status", newEnum(journalStatuses,
		enumHint("proposal: proposed, accepted, rejected, withdrawn; applied_change: applied, reverted; experiment: running, completed, stopped; note: noted.")))
	f.String("title", "", "One line (at most 200 characters)")
	f.String("body", "", "The detail")
	f.String("agent", "", "Who wrote it, e.g. the agent's name")
	f.StringSlice("tags", nil, "Tags, comma-separated (replaces the tags it has)")
	f.String("subject-type", "", "What it is about: campaign, landing-page, keyword …")
	f.String("subject-ref", "", "That thing's id or name")
	f.String("related-id", "", "Another entry's id (from `p202 journal list`), e.g. the proposal a change applies")
	f.String("hypothesis", "", "What you expect to happen and why")
	f.String("metric", "", "The metric that decides it, e.g. ctr or roi")
	f.String("expected", "", "The value or change expected, e.g. +10%")
	f.String("horizon-days", "", "Days until it is judged (1 to 365)")
	f.String("outcome", "", "What happened")
	f.String("revenue", "", "Revenue it brought; provisional until confirmed")
	f.String("currency", "", "Three-letter code, needed with --revenue")
	f.String("revenue-state", "", "Whether the revenue is settled")
	enumFlag(cmd, "revenue-state", newEnum(journalRevenueStates, enumHint("confirmed is accepted from 30 days after the entry's date.")))
	f.String("occurred-at", "", "When it happened: a date in the account's timezone, a time with its offset, or Unix seconds (default now)")
}

func init() {
	f := journalListCmd.Flags()
	f.String("kind", "", "Kind of entry")
	enumFlag(journalListCmd, "kind", newEnum(journalKinds))
	f.String("status", "", "Status")
	enumFlag(journalListCmd, "status", newEnum(journalStatuses))
	f.String("query", "", "Words the entry must hold (title, body, hypothesis, metric, outcome, tags, subject)")
	f.String("tag", "", "A whole tag")
	f.String("subject-type", "", "What it is about, e.g. campaign")
	f.String("subject-ref", "", "That thing's id or name")
	f.String("agent", "", "Who wrote it")
	f.String("time-from", "", "From this date (YYYY-MM-DD in the account's timezone) or time")
	f.String("time-to", "", "To this date or time")
	f.String("revenue-state", "", "Whether its revenue is settled")
	enumFlag(journalListCmd, "revenue-state", newEnum(journalRevenueStates))
	f.Bool("confirm-due", false, "Only entries whose provisional revenue can now be confirmed")
	f.String("limit", "", "Entries to answer (default 50, at most 500)")
	f.String("offset", "", "Entries to pass over")

	journalCreateCmd.Flags().String("kind", "", "What the entry is")
	enumFlag(journalCreateCmd, "kind", newEnum(journalKinds))
	registerJournalFieldFlags(journalCreateCmd)
	registerIdempotencyKeyFlag(journalCreateCmd)
	registerJournalFieldFlags(journalUpdateCmd)
	journalUpdateCmd.Flags().StringSlice("clear", nil, "Fields to empty: "+strings.Join(journalNullable, ", "))
	registerDeleteFlags(journalDeleteCmd, "journal entry")
	journalExportCmd.Flags().StringP("output", "o", "", "Write to this file instead of stdout")

	journalCmd.AddCommand(journalListCmd, journalGetCmd, journalCreateCmd, journalUpdateCmd, journalDeleteCmd, journalExportCmd)
	rootCmd.AddCommand(journalCmd)
}
