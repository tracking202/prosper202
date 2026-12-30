package cmd

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"regexp"
	"strconv"
	"strings"

	"github.com/spf13/cobra"

	"p202/internal/api"
	"p202/internal/output"
)

// The audit log (GET /audit, /audit/verify, /audit/settings; PUT /audit/settings).

const (
	auditMaxPage         = 500
	auditMinRetention    = 30
	auditMaxRetention    = 36500
	auditRetentionZero   = "0 keeps every entry; e.g. --days 730 keeps two years."
	auditAdminOnlyChecks = "an Admin's key with audit:read"
)

var auditHashPattern = regexp.MustCompile(`^[0-9a-f]{64}$`)

var auditCmd = &cobra.Command{
	Use:   "audit",
	Short: "The audit log: who changed what, when and from where",
	Long: "Every write made in the pages and through the API, one entry each: the user, the key or session, the\n" +
		"record and the names of the fields written (never their values). Entries are only ever added, and each\n" +
		"carries a hash of the one before it, so a change made to the log later shows in `p202 audit verify`.\n" +
		"An account reads its own entries; an Admin reads any account's.",
	Example: "  p202 audit list --entity campaigns --entity-id 12\n" +
		"  p202 audit list --user-id all --order asc --all --ndjson > audit.ndjson\n" +
		"  p202 audit verify",
}

type auditPage struct {
	Data       []json.RawMessage `json:"data"`
	NextCursor *string           `json:"next_cursor"`
	Complete   bool              `json:"complete"`
	Recording  bool              `json:"recording"`
}

var auditListCmd = &cobra.Command{
	Use:   "list",
	Short: "Who changed what, newest first",
	Long: "Entries are listed newest first, or in the order they were committed with --order asc. seq is an entry's\n" +
		"place in the log and never changes: to export what is new since the last run, pass the highest seq you\n" +
		"have as --cursor with --order asc. --all reads every page.",
	Example: "  p202 audit list --action delete --time-from 2026-01-01\n" +
		"  p202 audit list --order asc --cursor 1500 --all --ndjson",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		params, err := auditListParams(cmd)
		if err != nil {
			return err
		}
		all, _ := cmd.Flags().GetBool("all")
		if all && params["limit"] == "" {
			params["limit"] = strconv.Itoa(auditMaxPage)
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, page, err := auditFetch(c, params)
		if err != nil {
			return err
		}
		if all {
			rows := page.Data
			for page.NextCursor != nil {
				if *page.NextCursor == params["cursor"] {
					return withHint(errors.New("the server gave the same cursor twice, so the rest of the log cannot be read"),
						"Read it a page at a time: p202 audit list --cursor <seq>")
				}
				params["cursor"] = *page.NextCursor
				if _, page, err = auditFetch(c, params); err != nil {
					return fmt.Errorf("reading the entries after %s: %w", params["cursor"], err)
				}
				rows = append(rows, page.Data...)
			}
			if rows == nil {
				rows = []json.RawMessage{}
			}
			if data, err = json.Marshal(auditPage{Data: rows, Complete: page.Complete, Recording: page.Recording}); err != nil {
				return fmt.Errorf("encoding the entries: %w", err)
			}
		}
		if err := render(data); err != nil {
			return err
		}
		if page.NextCursor != nil {
			noteForPeople(cmd, "More entries: p202 audit list --cursor "+*page.NextCursor+" with the same filters, or --all")
		}
		if !page.Recording {
			noteForPeople(cmd, "This install does not keep the log at present: its 202-config.php has a DB class of its own. Copy the DB class from 202-config-sample.php.")
		}
		return nil
	},
}

func auditFetch(c *api.Client, params map[string]string) ([]byte, auditPage, error) {
	var page auditPage
	data, err := c.Get("audit", params)
	if err != nil {
		return nil, page, auditError(err)
	}
	dec := json.NewDecoder(bytes.NewReader(data))
	if err := dec.Decode(&page); err != nil {
		return nil, page, withHint(fmt.Errorf("reading the audit log's answer: %w", err), "The install may be older than 1.9.83; `p202 system version` says.")
	}
	return data, page, nil
}

// auditError says what an install from before the log, or a key without the scope, needs.
func auditError(err error) error {
	return withStatusHint(err,
		statusHint{status: 404, hint: "The audit log is there from Prosper202 1.9.83; `p202 system version` says what this install runs."},
		statusHint{status: 403, hint: "The key needs the audit:read scope; other accounts' entries, the check and the settings need an Admin's key."})
}

func auditListParams(cmd *cobra.Command) (map[string]string, error) {
	params := map[string]string{}
	for _, f := range []string{"entity", "entity_id", "action", "surface", "actor_user_id", "time_from", "time_to", "user_id", "order", "cursor", "limit"} {
		if !cmd.Flags().Changed(f) {
			continue
		}
		v, _ := cmd.Flags().GetString(f)
		v = strings.TrimSpace(v)
		if v == "" {
			return nil, validationError("--%s is empty", f).WithHint("Leave the flag out to list every value.")
		}
		switch f {
		case "limit":
			if n, err := strconv.Atoi(v); err != nil || !isAllDigits(v) || n < 1 || n > auditMaxPage {
				return nil, validationError("invalid --limit %q: a whole number from 1 to %d", v, auditMaxPage).
					WithHint("Use --all to read every page.")
			}
		case "cursor":
			if !isAllDigits(v) {
				return nil, validationError("invalid --cursor %q: an entry's seq, a whole number", v).
					WithHint("Use the seq of the last entry you have.")
			}
		case "actor_user_id", "user_id":
			if f == "user_id" && v == "all" {
				break
			}
			if !isAllDigits(v) {
				return nil, validationError("invalid --%s %q: a user id", f, v).WithHint("`p202 user list` shows the ids.")
			}
		}
		params[f] = v
	}
	return params, nil
}

var auditVerifyCmd = &cobra.Command{
	Use:   "verify [--seq <n> --hash <hash>]",
	Short: "Check that no entry was changed or removed",
	Long: "Reads the whole log and recomputes every hash. It fails, with exit code 4, when an entry or its place was\n" +
		"changed. Someone who can write to the database could write the whole log again from the start: to show\n" +
		"that too, keep the head this prints somewhere else, and give it back later as --seq and --hash (entries\n" +
		"and head of an earlier answer). Needs " + auditAdminOnlyChecks + ".",
	Example: "  p202 audit verify --json\n" +
		"  p202 audit verify --seq 1500 --hash 46d8ee2e1317c621258289afbb4942d0549e98fe0d8dbcd9fd268f9533a8dc12",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		seq, _ := cmd.Flags().GetString("seq")
		hash, _ := cmd.Flags().GetString("hash")
		params := map[string]string{}
		if cmd.Flags().Changed("seq") || cmd.Flags().Changed("hash") {
			if n, err := strconv.Atoi(seq); err != nil || !isAllDigits(seq) || n < 1 || !auditHashPattern.MatchString(hash) {
				return validationError("--seq and --hash go together: an entry's number, and its hash of 64 hex digits").
					WithHint("Both are in an earlier `p202 audit verify --json`: entries and head.")
			}
			params["seq"], params["hash"] = seq, hash
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("audit/verify", params)
		if err != nil {
			return auditError(err)
		}
		var answer struct {
			Data struct {
				Intact   *bool    `json:"intact"`
				Problems []string `json:"problems"`
			} `json:"data"`
		}
		if err := json.Unmarshal(data, &answer); err != nil || answer.Data.Intact == nil {
			if err == nil {
				err = errors.New("intact is missing")
			}
			return withHint(fmt.Errorf("the check did not say whether the log is intact: %w", err), "Run it again; `p202 system errors` may say more.")
		}
		if !*answer.Data.Intact {
			return &CLIError{
				Category: "server",
				Message:  "the audit log is not as it was written: " + strings.Join(answer.Data.Problems, "; "),
				ExitCode: ExitServer,
				Hint:     "Keep a copy of the database as it is, and compare the entries from the first one named with a backup or an earlier export.",
			}
		}
		return render(data)
	},
}

var auditRetentionCmd = &cobra.Command{
	Use:   "retention",
	Short: "How long entries are kept (for ever unless set)",
}

var auditRetentionShowCmd = &cobra.Command{
	Use:   "show",
	Short: "Days entries are kept (0: for ever)",
	Args:  cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("audit/settings", nil)
		if err != nil {
			return auditError(err)
		}
		return render(data)
	},
}

var auditRetentionSetCmd = &cobra.Command{
	Use:   "set --days <n>",
	Short: "Remove entries older than n days (0 keeps all)",
	Long: "For the whole install. The cron job removes the entries, which cannot be recovered, and logs that it did.\n" +
		"Their hashes stay, so what is left can still be checked. --force skips the question. Cannot be staged.\n" +
		"Needs an Admin's key with audit:write.",
	Example: "  p202 audit retention set --days 730\n  p202 audit retention set --days 0",
	Args:    cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := refuseStagedSystem(cmd); err != nil {
			return err
		}
		days, given, err := systemDaysFlag(cmd, "days", 0, auditMaxRetention, auditRetentionZero)
		if err != nil {
			return err
		}
		if !given {
			return validationError("--days is required: how many days of the audit log to keep").WithHint("%s", auditRetentionZero)
		}
		if days != 0 && days < auditMinRetention {
			return validationError("--days %d is too few: the audit log is kept for %d days or more, or for ever", days, auditMinRetention).
				WithHint("%s", auditRetentionZero)
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		if err := c.BindTaskReads(); err != nil {
			return err
		}
		data, err := c.Get("audit/settings", nil)
		if err != nil {
			return auditError(err)
		}
		var current struct {
			Data struct {
				RetentionDays *int `json:"retention_days"`
			} `json:"data"`
		}
		if err := json.Unmarshal(data, &current); err != nil || current.Data.RetentionDays == nil {
			if err == nil {
				err = errors.New("retention_days is missing")
			}
			return systemMalformed("reading the audit log's settings", err)
		}
		was := *current.Data.RetentionDays
		if force, _ := cmd.Flags().GetBool("force"); !force && days > 0 && (was == 0 || days < was) {
			fmt.Fprintf(os.Stderr, "Entries are %s now. This has the cron job remove those older than %d days, for every account on this install. They cannot be recovered.\n",
				map[bool]string{true: "kept for ever", false: fmt.Sprintf("kept for %d days", was)}[was == 0], days)
			ok, err := confirmAction(cmd, "Keep only %d days of the audit log?", days)
			if err != nil {
				return err
			}
			if !ok {
				fmt.Fprintln(os.Stderr, "Cancelled.")
				return nil
			}
		}
		data, err = c.Put("audit/settings", map[string]interface{}{"retention_days": days})
		if err != nil {
			return auditError(err)
		}
		if err := render(data); err != nil {
			return err
		}
		if days == 0 {
			output.Success("Every entry is kept.")
		} else {
			output.Success("Entries are kept for %d days.", days)
		}
		return nil
	},
}

func init() {
	auditListCmd.Flags().String("entity", "", "Only this kind of record, by its API name, e.g. campaigns or api-keys (a wrong name lists them all)")
	auditListCmd.Flags().String("entity_id", "", "Only the record with this id (from that kind's own list, e.g. `p202 campaign list`)")
	auditListCmd.Flags().String("action", "", "Only this action, e.g. create, update or delete")
	auditListCmd.Flags().String("surface", "", "Only writes made from here ({values})")
	enumFlag(auditListCmd, "surface", newEnum([]string{"ui", "api_v3", "api_v1", "cron", "cli"}))
	auditListCmd.Flags().String("actor_user_id", "", "Only changes this user made (from `p202 user list`)")
	auditListCmd.Flags().String("time_from", "", "Changes made from this time on: YYYY-MM-DD, an ISO 8601 time or a Unix time")
	auditListCmd.Flags().String("time_to", "", "Changes made up to this time; a date takes in the whole day")
	auditListCmd.Flags().String("user_id", "", "Another account's entries (from `p202 user list`), or all (Admin only; default: your own account's)")
	auditListCmd.Flags().String("order", "", "Oldest or newest first ({values}; default desc)")
	enumFlag(auditListCmd, "order", newEnum([]string{"asc", "desc"}))
	auditListCmd.Flags().String("cursor", "", "Continue after the entry with this seq")
	auditListCmd.Flags().StringP("limit", "l", "", "Entries to a page, 1 to 500 (default 100)")
	auditListCmd.Flags().Bool("all", false, "Read every page")

	auditVerifyCmd.Flags().String("seq", "", "An entry noted earlier: entries of an earlier answer")
	auditVerifyCmd.Flags().String("hash", "", "Its hash: head of that answer")

	auditRetentionSetCmd.Flags().String("days", "", "Days to keep, 30 to 36500, or 0 for ever")
	auditRetentionSetCmd.Flags().BoolP("force", "f", false, "Do not ask")

	auditRetentionCmd.AddCommand(auditRetentionShowCmd, auditRetentionSetCmd)
	auditCmd.AddCommand(auditListCmd, auditVerifyCmd, auditRetentionCmd)
	rootCmd.AddCommand(auditCmd)
}
