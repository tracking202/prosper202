package cmd

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"regexp"
	"slices"
	"strconv"
	"strings"

	"p202/internal/api"
	"p202/internal/output"

	"github.com/spf13/cobra"
)

// One person's data (/api/v3/privacy): what the account holds about them,
// its deletion, and the record of each request.

var (
	privacyVisitorPattern = regexp.MustCompile(`^[0-9a-f]{32}$`)
	privacyHashPattern    = regexp.MustCompile(`^[0-9a-f]{64}$`)
	privacyStates         = []string{"received", "started", "done", "partial", "failed"}
	privacySubjectFlags   = []string{"visitor-id", "click-id", "email", "email-sha256", "request-id"}
)

var privacyCmd = &cobra.Command{
	Use:   "privacy",
	Short: "Export or delete what the account holds about one person, and the record of those requests",
}

func addPrivacySubjectFlags(cmd *cobra.Command) {
	cmd.Flags().String("visitor-id", "", "The person's p202vid cookie (32 hex; the tracking domain's privacy page shows it to them)")
	cmd.Flags().String("click-id", "", "One of the person's clicks")
	cmd.Flags().String("email", "", "The person's email address: hashed here, only the hash is sent")
	cmd.Flags().String("email-sha256", "", "SHA-256 of the trimmed, lower-case address, in hex")
	cmd.Flags().String("request-id", "", "A visitor's own request (see `p202 privacy requests --state received`)")
}

// privacySubject reads the one flag that names the person into the body.
func privacySubject(cmd *cobra.Command) (map[string]interface{}, error) {
	var given []string
	for _, f := range privacySubjectFlags {
		if cmd.Flags().Changed(f) {
			given = append(given, f)
		}
	}
	if len(given) != 1 {
		what := "name the person"
		if len(given) > 1 {
			what = fmt.Sprintf("name the person once, not with --%s", strings.Join(given, " and --"))
		}
		return nil, validationError("%s: exactly one of --%s", what, strings.Join(privacySubjectFlags, ", --")).
			WithHint("E.g. `p202 privacy export --click-id 940001`.")
	}
	flag := given[0]
	v, _ := cmd.Flags().GetString(flag)
	v = strings.TrimSpace(v)
	switch flag {
	case "click-id", "request-id":
		id, err := strconv.ParseInt(v, 10, 64)
		if err != nil || id <= 0 || strconv.FormatInt(id, 10) != v {
			hint := "Find click ids with `p202 click list`."
			if flag == "request-id" {
				hint = "Find request ids with `p202 privacy requests`."
			}
			return nil, validationError("--%s must be a positive whole number, got %q", flag, v).WithHint("%s", hint)
		}
		return map[string]interface{}{strings.ReplaceAll(flag, "-", "_"): id}, nil
	case "visitor-id":
		v = strings.ToLower(v)
		if !privacyVisitorPattern.MatchString(v) {
			return nil, validationError("--visitor-id must be 32 hex characters, the value of the p202vid cookie").
				WithHint("The visitor sees theirs on the tracking domain's privacy page. With only a click, use --click-id.")
		}
		return map[string]interface{}{"visitor_id": v}, nil
	case "email":
		if !strings.Contains(v, "@") {
			return nil, validationError("--email must be an address, such as ada@example.com").
				WithHint("For a hash you already have, use --email-sha256.")
		}
		sum := sha256.Sum256([]byte(strings.ToLower(v)))
		return map[string]interface{}{"email_sha256": hex.EncodeToString(sum[:])}, nil
	default:
		v = strings.ToLower(v)
		if !privacyHashPattern.MatchString(v) {
			return nil, validationError("--email-sha256 must be 64 hex characters").
				WithHint("To have the address hashed for you, use --email.")
		}
		return map[string]interface{}{"email_sha256": v}, nil
	}
}

// privacyRequestError names what an old server lacks, and what to do when a delete stopped part way.
func privacyRequestError(err error, body map[string]interface{}, deleting bool) error {
	var apiErr *api.APIError
	if errors.As(err, &apiErr) && apiErr.Status == 404 {
		if _, ok := body["request_id"]; ok {
			return withHint(err, "List the requests with `p202 privacy requests`. If that is a 404 too, this server has no privacy API: upgrade Prosper202 to 1.9.83.")
		}
		return withHint(err, "This server has no privacy API: upgrade Prosper202 to 1.9.83.")
	}
	var reqErr *api.RequestError
	if deleting && ((errors.As(err, &apiErr) && apiErr.Status >= 500) || errors.As(err, &reqErr)) {
		return withHint(err, "Part of the person's data may be deleted. Run the same command again: it finishes what is left. `p202 privacy requests` shows how the last one ended.")
	}
	return err
}

type privacyDeleteAnswer struct {
	Data struct {
		DryRun      bool             `json:"dry_run"`
		RequestID   int64            `json:"request_id"`
		Complete    *bool            `json:"complete"`
		WouldDelete map[string]int64 `json:"would_delete"`
		Deleted     map[string]int64 `json:"deleted"`
		Kept        []struct {
			What  string `json:"what"`
			Count int64  `json:"count"`
			Why   string `json:"why"`
		} `json:"kept"`
	} `json:"data"`
}

func readPrivacyDelete(data []byte, dryRun bool) (privacyDeleteAnswer, map[string]int64, error) {
	var a privacyDeleteAnswer
	bad := func(err error) (privacyDeleteAnswer, map[string]int64, error) {
		return a, nil, &CLIError{Category: "server", ExitCode: ExitServer, Cause: err,
			Message: fmt.Sprintf("the server's answer is not the privacy API's (%v)", err),
			Hint:    "Check the server with `p202 system health`; a proxy in front of it may have answered instead."}
	}
	if err := json.Unmarshal(data, &a); err != nil {
		return bad(err)
	}
	counts := a.Data.Deleted
	if dryRun {
		counts = a.Data.WouldDelete
	}
	if a.Data.DryRun != dryRun || a.Data.Complete == nil {
		return bad(errors.New("dry_run or complete is missing or wrong"))
	}
	for _, k := range []string{"clicks", "conversions", "customers", "identity_signals"} {
		if _, ok := counts[k]; !ok {
			return bad(fmt.Errorf("the count of %s is missing", k))
		}
	}
	return a, counts, nil
}

func privacyWhat(counts map[string]int64) string {
	return fmt.Sprintf("%d click(s), %d conversion(s), %d customer record(s) and %d identity signal(s)",
		counts["clicks"], counts["conversions"], counts["customers"], counts["identity_signals"])
}

func renderPrivacyDelete(data []byte, a privacyDeleteAnswer, counts map[string]int64) error {
	opts := renderOpts()
	opts.ExactNumbers = true
	if !jsonOutput {
		encoded, err := json.Marshal(map[string]interface{}{"data": counts})
		if err != nil {
			return fmt.Errorf("encoding the privacy deletion: %w", err)
		}
		data = encoded
	}
	if err := output.RenderWith(data, opts); err != nil {
		return err
	}
	for _, k := range a.Data.Kept {
		fmt.Fprintf(os.Stderr, "Stays: %d %s (%s).\n", k.Count, k.What, k.Why)
	}
	return nil
}

func runPrivacyDelete(cmd *cobra.Command, args []string) error {
	if err := refuseStagedUpdate(cmd); err != nil {
		return err
	}
	body, err := privacySubject(cmd)
	if err != nil {
		return err
	}
	dryRun, _ := cmd.Flags().GetBool("dry-run")
	force, _ := cmd.Flags().GetBool("force")
	c, err := api.NewFromConfig()
	if err != nil {
		return err
	}
	data, err := c.PostUpdate("privacy/delete", map[string]string{"dry_run": "1"}, body)
	if err != nil {
		return privacyRequestError(err, body, false)
	}
	check, counts, err := readPrivacyDelete(data, true)
	if err != nil {
		return err
	}
	if dryRun || !force {
		if err := renderPrivacyDelete(data, check, counts); err != nil {
			return err
		}
	}
	if dryRun {
		output.Success("Dry run: deleting would remove %s. Nothing was deleted.", privacyWhat(counts))
		return nil
	}
	if !force {
		fmt.Fprintf(os.Stderr, "Deleting removes %s. It cannot be undone.\n", privacyWhat(counts))
		ok, err := confirmAction(cmd, "Delete this person's data?")
		if err != nil {
			return err
		}
		if !ok {
			fmt.Fprintln(os.Stderr, "Cancelled.")
			return nil
		}
	}
	// Sent also when nothing was found: the request is on the record, and answered.
	data, err = c.PostUpdate("privacy/delete", nil, body)
	if err != nil {
		return privacyRequestError(err, body, true)
	}
	done, counts, err := readPrivacyDelete(data, false)
	if err != nil {
		return err
	}
	if err := renderPrivacyDelete(data, done, counts); err != nil {
		return err
	}
	output.Success("Deleted %s. Request %d on the record.", privacyWhat(counts), done.Data.RequestID)
	if !*done.Data.Complete {
		fmt.Fprintln(os.Stderr, "This person has more clicks than one request deletes. Run the same command again for the rest.")
	}
	return nil
}

var privacyExportCmd = &cobra.Command{
	Use:   "export",
	Short: "Everything the account holds about one person, as JSON",
	Long: "Answers a person who asks what you hold about them: their clicks, conversions, consent\n" +
		"choices, identity links, app installs and customer records, as JSON on stdout. Name them\n" +
		"with one of --visitor-id, --click-id, --email, --email-sha256 or --request-id; their other\n" +
		"devices are found through the identity graph and their conversions' customer.\n\n" +
		"Check first that the person asking is the person named. Each export is on the record\n" +
		"(`p202 privacy requests`).",
	Example: "  p202 privacy export --click-id 940001 > person.json\n" +
		"  p202 privacy export --email ada@example.com",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := refuseStagedUpdate(cmd); err != nil {
			return err
		}
		body, err := privacySubject(cmd)
		if err != nil {
			return err
		}
		if csvOutput || ndjsonOutput || quietOutput {
			return validationError("privacy export writes JSON only: a person's data is several lists").
				WithHint("Drop the output flag; pick a list with jq, e.g. `p202 privacy export --click-id 940001 | jq .data.clicks`.")
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.PostUpdate("privacy/export", nil, body)
		if err != nil {
			return privacyRequestError(err, body, false)
		}
		var a struct {
			Data struct {
				Complete *bool            `json:"complete"`
				Counts   map[string]int64 `json:"counts"`
			} `json:"data"`
		}
		if err := json.Unmarshal(data, &a); err != nil || a.Data.Complete == nil || a.Data.Counts == nil {
			return &CLIError{Category: "server", ExitCode: ExitServer, Cause: err,
				Message: "the server's answer is not the privacy API's (complete or counts is missing)",
				Hint:    "Check the server with `p202 system health`; a proxy in front of it may have answered instead."}
		}
		opts := renderOpts()
		opts.JSON = true
		opts.ExactNumbers = true
		if err := output.RenderWith(data, opts); err != nil {
			return err
		}
		if !*a.Data.Complete {
			fmt.Fprintln(os.Stderr, "This person has more clicks than one export holds; the rest are not in it.")
		}
		output.Success("Exported %d click(s), %d conversion(s) and %d customer record(s).", a.Data.Counts["clicks"], a.Data.Counts["conversions"], a.Data.Counts["customers"])
		return nil
	},
}

var privacyRequestsCmd = &cobra.Command{
	Use:   "requests",
	Short: "Exports and deletions run, and the deletions visitors asked for",
	Long: "Lists each export and deletion that was run (by whom, when, how it ended, how much it\n" +
		"covered) and each deletion a visitor asked for on the tracking domain's privacy page,\n" +
		"newest first. `--state received` lists the ones waiting for you; carry one out with\n" +
		"`p202 privacy delete --request-id <id>`.",
	Example: "  p202 privacy requests --state received",
	Args:    cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		params := map[string]string{}
		if v, _ := cmd.Flags().GetString("state"); v != "" {
			if !slices.Contains(privacyStates, v) {
				return validationError("--state must be one of %s, got %q", strings.Join(privacyStates, ", "), v)
			}
			params["state"] = v
		}
		for _, f := range []string{"limit", "offset"} {
			if v, _ := cmd.Flags().GetString(f); v != "" {
				params[f] = v
			}
		}
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		data, err := c.Get("privacy/requests", params)
		if err != nil {
			return privacyRequestError(err, nil, false)
		}
		return render(data)
	},
}

func init() {
	addPrivacySubjectFlags(privacyExportCmd)
	del := &cobra.Command{
		Use:   "delete",
		Short: "Delete everything the account holds about one person",
		Long: "Answers a person who asks to be deleted: their clicks go, their conversions are marked\n" +
			"deleted with the address and browser blanked, their customer records lose every name,\n" +
			"contact and alias, and their identity graph rows go. Name them as in `p202 privacy export`.\n\n" +
			"It checks first and says what would go, then asks (--force skips the question; --dry-run\n" +
			"stops after the check). Revenue amounts stay in your totals under a nameless customer.\n" +
			"What ad platforms and webhooks already received is not reached. It cannot be undone.\n" +
			"One that stops part way is finished by running it again.",
		Example: "  p202 privacy delete --email ada@example.com --dry-run\n" +
			"  p202 privacy delete --request-id 12",
		Args: cobra.NoArgs,
		RunE: runPrivacyDelete,
	}
	addPrivacySubjectFlags(del)
	del.Flags().Bool("dry-run", false, "Say what would go, and delete nothing")
	del.Flags().BoolP("force", "f", false, "Delete without asking")
	privacyRequestsCmd.Flags().String("state", "", "Only requests in this state: "+strings.Join(privacyStates, ", "))
	privacyRequestsCmd.Flags().String("limit", "", "Rows per page (1-500)")
	privacyRequestsCmd.Flags().String("offset", "", "Rows to skip")
	privacyCmd.AddCommand(privacyExportCmd, del, privacyRequestsCmd)
	rootCmd.AddCommand(privacyCmd)
}
