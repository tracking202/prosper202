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
	privacyStates         = []string{"received", "started", "done", "partial", "failed", "dismissed"}
	privacySubjectFlags   = []string{"visitor-id", "click-id", "email", "email-sha256", "request-id"}
)

var privacyCmd = &cobra.Command{
	Use:   "privacy",
	Short: "Export or delete what the account holds about one person, and the record of those requests",
}

func addPrivacySubjectFlags(cmd *cobra.Command) {
	cmd.Flags().String("visitor-id", "", "The person's p202vid cookie, 32 hex: they read it to you from your privacy page (its address: visitor_page in `p202 privacy requests`)")
	cmd.Flags().String("click-id", "", "One of the person's clicks (from `p202 click list`)")
	cmd.Flags().String("email", "", "The person's email address: hashed here, only the hash is sent")
	cmd.Flags().String("email-sha256", "", "SHA-256 of the trimmed, lower-case address, in hex")
	cmd.Flags().String("request-id", "", "A visitor's own request (from `p202 privacy requests --state received`)")
	cmd.Flags().Bool("include-linked", false, "Also the customers and clicks that only an unsigned customer id or a page's id ties to them; check they are the same person")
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
	body := map[string]interface{}{}
	if linked, _ := cmd.Flags().GetBool("include-linked"); linked {
		body["include_linked"] = true
	}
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
		body[strings.ReplaceAll(flag, "-", "_")] = id
	case "visitor-id":
		v = strings.ToLower(v)
		if !privacyVisitorPattern.MatchString(v) {
			return nil, validationError("--visitor-id must be 32 hex characters, the value of the p202vid cookie").
				WithHint("The visitor sees theirs on the tracking domain's privacy page. With only a click, use --click-id.")
		}
		body["visitor_id"] = v
	case "email":
		if !strings.Contains(v, "@") {
			return nil, validationError("--email must be an address, such as ada@example.com").
				WithHint("For a hash you already have, use --email-sha256.")
		}
		sum := sha256.Sum256([]byte(strings.ToLower(v)))
		body["email_sha256"] = hex.EncodeToString(sum[:])
	default:
		v = strings.ToLower(v)
		if !privacyHashPattern.MatchString(v) {
			return nil, validationError("--email-sha256 must be 64 hex characters").
				WithHint("To have the address hashed for you, use --email.")
		}
		body["email_sha256"] = v
	}
	return body, nil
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

type privacyRow struct {
	What  string `json:"what"`
	Count int64  `json:"count"`
	Why   string `json:"why"`
}

// The server's reasons name the API's fields.
var privacyFlagNames = strings.NewReplacer("send include_linked: true", "use --include-linked", "email_sha256", "--email or --email-sha256")

// printPrivacyLeftOut says what may be the person's and is not in the answer.
func printPrivacyLeftOut(rows []privacyRow) {
	for _, r := range rows {
		fmt.Fprintf(os.Stderr, "Left out: %d %s (%s)\n", r.Count, r.What, privacyFlagNames.Replace(r.Why))
	}
}

type privacyDeleteAnswer struct {
	Data struct {
		DryRun      bool             `json:"dry_run"`
		RequestID   int64            `json:"request_id"`
		Complete    *bool            `json:"complete"`
		WouldDelete map[string]int64 `json:"would_delete"`
		Deleted     map[string]int64 `json:"deleted"`
		LeftOut     []privacyRow     `json:"left_out"`
		Kept        []privacyRow     `json:"kept"`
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
	printPrivacyLeftOut(a.Data.LeftOut)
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
		fmt.Fprintln(os.Stderr, "This person is not all deleted yet. Run the same command again for the rest.")
	}
	return nil
}

var privacyExportCmd = &cobra.Command{
	Use:   "export",
	Short: "Everything the account holds about one person, as JSON",
	Long: "Answers a person who asks what you hold about them: their clicks, conversions, consent\n" +
		"choices, identity links, app installs and customer records, as JSON on stdout. Name them\n" +
		"with one of --visitor-id, --click-id, --email, --email-sha256 or --request-id.\n\n" +
		"A person is the clicks of one browser's cookie, the customers a signed id or your server\n" +
		"named on them, and those customers' other clicks. What only an unsigned id ties to them is\n" +
		"named as left out; --include-linked adds it, once you know it is the same person.\n\n" +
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
				LeftOut  []privacyRow     `json:"left_out"`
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
		printPrivacyLeftOut(a.Data.LeftOut)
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
		"`p202 privacy delete --request-id <id>`, or turn it down with `p202 privacy dismiss <id>`.",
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

var privacyDismissCmd = &cobra.Command{
	Use:   "dismiss <request-id>...",
	Short: "Turn down deletions visitors asked for, such as a flood of made-up ones",
	Long: "Takes requests in state `received` (`p202 privacy requests --state received`) off the\n" +
		"waiting list without deleting anything, at most 1000 at a time. What a request held to\n" +
		"find its person goes with it, so it cannot be carried out later; whoever sent it is\n" +
		"opted out already and may ask again. It asks first; --force skips the question.",
	Example: "  p202 privacy dismiss 12 13\n" +
		"  p202 privacy requests --state received --limit 500 --json | jq '.data[].request_id' | xargs p202 privacy dismiss --force",
	Args: cobra.MinimumNArgs(1),
	RunE: func(cmd *cobra.Command, args []string) error {
		if err := refuseStagedUpdate(cmd); err != nil {
			return err
		}
		ids := make([]int64, 0, len(args))
		for _, arg := range args {
			id, err := strconv.ParseInt(arg, 10, 64)
			if err != nil || id <= 0 || strconv.FormatInt(id, 10) != arg {
				return validationError("a request id must be a positive whole number, got %q", arg).
					WithHint("Find them with `p202 privacy requests --state received`.")
			}
			ids = append(ids, id)
		}
		if len(ids) > 1000 {
			return validationError("at most 1000 requests are dismissed at a time, got %d", len(ids)).
				WithHint("Run it again for the rest.")
		}
		force, _ := cmd.Flags().GetBool("force")
		c, err := api.NewFromConfig()
		if err != nil {
			return err
		}
		if !force {
			ok, err := confirmAction(cmd, "Dismiss %d request(s) without deleting anything?", len(ids))
			if err != nil {
				return err
			}
			if !ok {
				fmt.Fprintln(os.Stderr, "Cancelled.")
				return nil
			}
		}
		data, err := c.PostUpdate("privacy/requests/dismiss", nil, map[string]interface{}{"request_ids": ids})
		if err != nil {
			return privacyRequestError(err, nil, false)
		}
		var a struct {
			Data struct {
				Dismissed  []int64 `json:"dismissed"`
				NotWaiting []int64 `json:"not_waiting"`
			} `json:"data"`
		}
		if err := json.Unmarshal(data, &a); err != nil || a.Data.Dismissed == nil {
			return &CLIError{Category: "server", ExitCode: ExitServer, Cause: err,
				Message: "the server's answer is not the privacy API's (dismissed is missing)",
				Hint:    "Check the server with `p202 system health`; a proxy in front of it may have answered instead."}
		}
		if err := render(data); err != nil {
			return err
		}
		output.Success("Dismissed %d request(s). Nothing was deleted.", len(a.Data.Dismissed))
		for _, id := range a.Data.NotWaiting {
			fmt.Fprintf(os.Stderr, "Request %d is not waiting: it was answered before, or is not this account's.\n", id)
		}
		return nil
	},
}

func init() {
	addPrivacySubjectFlags(privacyExportCmd)
	del := &cobra.Command{
		Use:   "delete",
		Short: "Delete everything the account holds about one person",
		Long: "Answers a person who asks to be deleted: their clicks go, their conversions are marked\n" +
			"deleted with the address and browser blanked, their customer records lose every name,\n" +
			"contact and alias, and their identity graph rows go. Name them as in `p202 privacy export`,\n" +
			"which also says who counts as one person.\n\n" +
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
	privacyDismissCmd.Flags().BoolP("force", "f", false, "Dismiss without asking")
	privacyCmd.AddCommand(privacyExportCmd, del, privacyRequestsCmd, privacyDismissCmd)
	rootCmd.AddCommand(privacyCmd)
}
