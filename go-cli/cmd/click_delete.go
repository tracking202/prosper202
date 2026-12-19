package cmd

import (
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"unicode/utf8"

	"p202/internal/api"
	"p202/internal/output"

	"github.com/spf13/cobra"
)

// ─── p202 click delete ──────────────────────────────────────────────────

// clickDeleteMax is ClickDeletion::MAX_CLICKS: the most clicks one request deletes.
const clickDeleteMax = 500

var clickDeleteHashPattern = regexp.MustCompile(`^[0-9a-f]{64}$`)

// clickDeleteFilterFlags are the filters `click delete` takes besides the
// window: GET /clicks's, as `click list` takes them.
var clickDeleteFilterFlags = append(append([]string{}, reportFilterFlags...), "click_lead", "click_bot", "filter_reason")

// clickDeleteTotals is what a check counts, or a delete removed, across the
// clicks. A count the server leaves out reads as 0 here; the ones the
// command says aloud are required (readClickDeleteAnswer).
type clickDeleteTotals struct {
	Clicks                   *int64 `json:"clicks"`
	Visits                   int64  `json:"visits"`
	Conversions              *int64 `json:"conversions"`
	RevenueEventsVoided      int64  `json:"revenue_events_voided"`
	GoalOutcomes             int64  `json:"goal_outcomes"`
	GoalOutcomesLive         *int64 `json:"goal_outcomes_live"`
	PostbacksUnsentCancelled int64  `json:"postbacks_unsent_cancelled"`
	PostbacksMayHaveBeenSent int64  `json:"postbacks_may_have_been_sent"`
}

type clickDeleteDone struct {
	ClicksDeleted *int64 `json:"clicks_deleted"`
	AlreadyGone   int64  `json:"already_gone"`
	Conversions   int64  `json:"conversions"`
	GoalOutcomes  int64  `json:"goal_outcomes"`
}

// clickDeleteAnswer is what POST /clicks/delete answers, read strictly: a
// count the command acts on that is missing is a malformed answer, never 0.
type clickDeleteAnswer struct {
	Data struct {
		DryRun         bool                         `json:"dry_run"`
		Mode           string                       `json:"mode"`
		Matching       *int64                       `json:"matching"`
		ThroughClickID *int64                       `json:"through_click_id"`
		SelectionHash  string                       `json:"selection_hash"`
		Clicks         []map[string]json.RawMessage `json:"clicks"`
		WouldDelete    *clickDeleteTotals           `json:"would_delete"`
		Deleted        *clickDeleteDone             `json:"deleted"`
	} `json:"data"`
}

func readClickDeleteAnswer(data []byte, what string, filter bool) (clickDeleteAnswer, error) {
	var a clickDeleteAnswer
	if err := json.Unmarshal(data, &a); err != nil {
		return a, updateMalformed(what, err)
	}
	d := a.Data
	switch {
	case d.Matching == nil:
		return a, updateMalformed(what, errors.New("matching is missing"))
	case filter && d.ThroughClickID == nil:
		return a, updateMalformed(what, errors.New("through_click_id is missing"))
	case filter && !clickDeleteHashPattern.MatchString(d.SelectionHash):
		return a, updateMalformed(what, errors.New("selection_hash is missing or malformed"))
	case d.DryRun && (d.WouldDelete == nil || d.WouldDelete.Clicks == nil || d.WouldDelete.Conversions == nil || d.WouldDelete.GoalOutcomesLive == nil):
		return a, updateMalformed(what, errors.New("would_delete or its counts are missing"))
	case !d.DryRun && (d.Deleted == nil || d.Deleted.ClicksDeleted == nil):
		return a, updateMalformed(what, errors.New("deleted or its count is missing"))
	}
	return a, nil
}

// clickDeleteBody reads the ids or the filter flags into the request body,
// refusing each bad value by name before any request (the server refuses
// them too). It reports whether the clicks are chosen by a filter.
func clickDeleteBody(cmd *cobra.Command, args []string) (map[string]interface{}, bool, error) {
	var filterFlags []string
	filter := map[string]interface{}{}
	for _, f := range append(append([]string{}, reportWindowFlags...), clickDeleteFilterFlags...) {
		if v, _ := cmd.Flags().GetString(f); v != "" {
			if !utf8.ValidString(v) {
				return nil, false, validationError("--%s must be valid UTF-8", kebab(f)).
					WithHint("Enter the filter as valid text before previewing the selection.")
			}
			filterFlags = append(filterFlags, f)
			filter[f] = v
		}
	}

	raw := append([]string{}, args...)
	if list, _ := cmd.Flags().GetString("ids"); list != "" {
		if len(args) > 0 {
			return nil, false, validationError("name the clicks with one id or with --ids, not both").
				WithHint("Put every id in --ids, e.g. --ids %s,940002.", args[0])
		}
		for _, part := range strings.Split(list, ",") {
			raw = append(raw, strings.TrimSpace(part))
		}
	}
	if len(raw) > 0 {
		if len(filterFlags) > 0 {
			return nil, false, validationError("name the clicks by id or by filter, not both: got %d id(s) and --%s",
				len(raw), kebab(filterFlags[0])).
				WithHint("Drop the ids to delete what the filters select, or drop the filters to delete just those clicks.")
		}
		if len(raw) > clickDeleteMax {
			return nil, false, validationError("%d click ids given; at most %d are deleted a run", len(raw), clickDeleteMax).
				WithHint("Delete them in runs of %d or fewer.", clickDeleteMax)
		}
		ids := make([]int64, 0, len(raw))
		seen := map[int64]bool{}
		for _, a := range raw {
			id, err := strconv.ParseInt(a, 10, 64)
			if err != nil || id <= 0 || strconv.FormatInt(id, 10) != a {
				return nil, false, validationError("%q is not a click id: a click id is a positive whole number, such as 940001", a).
					WithHint("Find click ids with `p202 click list`.")
			}
			if seen[id] {
				return nil, false, validationError("click %d is listed twice", id).WithHint("Name each click once.")
			}
			seen[id] = true
			ids = append(ids, id)
		}
		return map[string]interface{}{"click_ids": ids}, false, nil
	}

	if len(filterFlags) == 0 {
		return nil, false, validationError("name the clicks to delete: click ids, or a window and a filter").
			WithHint("E.g. `p202 click delete --ids 940001,940002`, or `p202 click delete --period today --ip 203.0.113.9 --dry-run`.")
	}
	period, _ := cmd.Flags().GetString("period")
	window := (period != "" && period != "alltime") || (filter["time_from"] != nil && filter["time_to"] != nil)
	narrowing := false
	for _, f := range filterFlags {
		if f != "period" && f != "time_from" && f != "time_to" {
			narrowing = true
		}
	}
	if !window {
		return nil, false, validationError("deleting by filter needs a window: --period, or --time-from and --time-to").
			WithHint("Add --period (such as today or last7) or --time-from and --time-to, so a delete never selects every click.")
	}
	if !narrowing {
		return nil, false, validationError("deleting by filter needs a filter besides the window, such as --aff-campaign-id or --ip").
			WithHint("Add the filter that marks the test clicks (`p202 click list` with the same flags shows them), so a delete never selects every click in the window.")
	}
	return map[string]interface{}{"filter": filter}, true, nil
}

// kebab is a flag as text shows it.
func kebab(flag string) string { return strings.ReplaceAll(flag, "_", "-") }

// renderClickDelete prints an answer: as the API sent it under --json,
// otherwise the clicks a check lists, or what a delete removed.
func renderClickDelete(data []byte, a clickDeleteAnswer) error {
	opts := renderOpts()
	opts.ExactNumbers = true
	if jsonOutput {
		output.RenderWith(data, opts)
		return nil
	}
	var payload interface{}
	if a.Data.DryRun {
		payload = a.Data.Clicks
	} else {
		d := a.Data.Deleted
		payload = map[string]interface{}{
			"clicks_deleted": *d.ClicksDeleted,
			"already_gone":   d.AlreadyGone,
			"conversions":    d.Conversions,
			"goal_outcomes":  d.GoalOutcomes,
		}
	}
	encoded, err := json.Marshal(map[string]interface{}{"data": payload})
	if err != nil {
		return fmt.Errorf("encoding the click deletion: %w", err)
	}
	output.RenderWith(encoded, opts)
	return nil
}

func clickDeletePreviewIDs(check clickDeleteAnswer) ([]string, error) {
	if int64(len(check.Data.Clicks)) != *check.Data.Matching || int64(len(check.Data.Clicks)) != *check.Data.WouldDelete.Clicks {
		return nil, updateMalformed("checking the clicks", errors.New("the listed click IDs do not match the preview counts"))
	}

	ids := make([]string, 0, len(check.Data.Clicks))
	var last int64
	for _, row := range check.Data.Clicks {
		var id int64
		if err := json.Unmarshal(row["click_id"], &id); err != nil || id <= last {
			return nil, updateMalformed("checking the clicks", errors.New("the listed click IDs are missing, invalid or out of order"))
		}
		last = id
		ids = append(ids, strconv.FormatInt(id, 10))
	}
	return ids, nil
}

func clickDeleteMatchesExplicitIDs(requested []int64, listed []string) bool {
	if len(requested) != len(listed) {
		return false
	}
	ids := slices.Clone(requested)
	slices.Sort(ids)
	for i, id := range ids {
		if strconv.FormatInt(id, 10) != listed[i] {
			return false
		}
	}
	return true
}

// clickDeleteWhat says what a check counted, in words.
func clickDeleteWhat(t *clickDeleteTotals) string {
	s := fmt.Sprintf("%d click(s) (%d visit(s)) with %d conversion(s) and %d goal outcome(s)",
		*t.Clicks, t.Visits, *t.Conversions, *t.GoalOutcomesLive)
	if t.RevenueEventsVoided > 0 {
		s += fmt.Sprintf("; %d customer revenue event(s) are voided", t.RevenueEventsVoided)
	}
	if t.PostbacksMayHaveBeenSent > 0 {
		s += fmt.Sprintf("; %d postback(s) that may have reached their destination get a retraction record. Delivery requires a configured correction URL", t.PostbacksMayHaveBeenSent)
	}
	if t.PostbacksUnsentCancelled > 0 {
		s += fmt.Sprintf("; %d pending postback delivery attempt(s) are cancelled", t.PostbacksUnsentCancelled)
	}
	return s
}

func runClickDelete(cmd *cobra.Command, args []string) error {
	if err := refuseStagedUpdate(cmd); err != nil {
		return err
	}
	body, byFilter, err := clickDeleteBody(cmd, args)
	if err != nil {
		return err
	}
	dryRun, _ := cmd.Flags().GetBool("dry-run")
	force, _ := cmd.Flags().GetBool("force")
	c, profile, err := api.NewFromConfigWithProfileName()
	if err != nil {
		return err
	}

	// The check: which clicks, and what goes with them.
	data, err := c.PostUpdate("clicks/delete", map[string]string{"dry_run": "1"}, body)
	if err != nil {
		return updateRequestError(err, "")
	}
	check, err := readClickDeleteAnswer(data, "checking the clicks", byFilter)
	if err != nil {
		return err
	}
	if !check.Data.DryRun {
		return updateMalformed("checking the clicks", errors.New("the response is not a dry run"))
	}
	mode := "click_ids"
	if byFilter {
		mode = "filter"
	}
	if check.Data.Mode != mode {
		return updateMalformed("checking the clicks", errors.New("the preview used a different selection mode"))
	}
	originalIDs, err := clickDeletePreviewIDs(check)
	if err != nil {
		return err
	}
	if !byFilter && !clickDeleteMatchesExplicitIDs(body["click_ids"].([]int64), originalIDs) {
		return updateMalformed("checking the clicks", errors.New("the preview lists different click IDs from those requested"))
	}
	totals := check.Data.WouldDelete
	if dryRun {
		if err := renderClickDelete(data, check); err != nil {
			return err
		}
		output.Success("Dry run: deleting would remove %s. Nothing was deleted. To act on this list later, preview the displayed IDs with --ids on profile %q.", clickDeleteWhat(totals), profile)
		return nil
	}
	if *check.Data.Matching == 0 {
		if err := renderClickDelete(data, check); err != nil {
			return err
		}
		output.Success("No click matches these filters, so there is nothing to delete. Check them with `p202 click list` and the same flags.")
		return nil
	}
	if !force {
		if err := renderClickDelete(data, check); err != nil {
			return err
		}
		fmt.Fprintf(os.Stderr, "Deleting removes %s. Reports stop counting them. This cannot be undone.\n", clickDeleteWhat(totals))
		fmt.Fprintln(os.Stderr, "Any activity added to these clicks before deletion can also be removed.")
		if byFilter {
			fmt.Fprintln(os.Stderr, "Clicks recorded after this check are left alone.")
		}
		ok, err := confirmAction(cmd, "Delete %d click(s)?", *totals.Clicks)
		if err != nil {
			return err
		}
		if !ok {
			fmt.Fprintln(os.Stderr, "Cancelled.")
			return nil
		}
	}

	// A filter's delete confirms the exact click IDs from the preview.
	if byFilter {
		body["expect_clicks"] = *check.Data.Matching
		body["through_click_id"] = *check.Data.ThroughClickID
		body["selection_hash"] = check.Data.SelectionHash
	}
	data, err = c.PostUpdate("clicks/delete", nil, body)
	if err != nil {
		return clickDeleteRequestError(err, byFilter, profile, originalIDs)
	}
	done, err := readClickDeleteAnswer(data, "deleting the clicks", false)
	if err != nil {
		return withHint(err, "%s", clickDeleteRecoveryHint(profile, originalIDs))
	}
	if done.Data.DryRun {
		err := updateMalformed("deleting the clicks", errors.New("the server returned a preview instead of the deletion result"))
		return withHint(err, "%s", clickDeleteRecoveryHint(profile, originalIDs))
	}
	d := done.Data.Deleted
	matching := *check.Data.Matching
	if done.Data.Mode != mode || *done.Data.Matching != matching || d.AlreadyGone < 0 || d.AlreadyGone > matching ||
		*d.ClicksDeleted != matching-d.AlreadyGone ||
		(byFilter && (done.Data.ThroughClickID == nil || *done.Data.ThroughClickID != *check.Data.ThroughClickID)) {
		err := updateMalformed("deleting the clicks", errors.New("the deletion result does not match the original preview"))
		return withHint(err, "%s", clickDeleteRecoveryHint(profile, originalIDs))
	}
	if err := renderClickDelete(data, done); err != nil {
		return err
	}
	gone := ""
	if d.AlreadyGone > 0 {
		gone = fmt.Sprintf(" %d were already gone.", d.AlreadyGone)
	}
	output.Success("Deleted %d click(s) with %d conversion(s) and %d goal outcome row(s).%s Reports leave them out once the data engine rebuilds those hours (its cron job).",
		*d.ClicksDeleted, d.Conversions, d.GoalOutcomes, gone)
	return nil
}

// clickDeleteRequestError attaches the next step to a failed delete without rerunning a filter.
func clickDeleteRequestError(err error, byFilter bool, profile string, originalIDs []string) error {
	var apiErr *api.APIError
	if errors.As(err, &apiErr) && apiErr.Status == 409 {
		if byFilter {
			return withHint(err, "The server says nothing was deleted. Review its reason and run the preview again with --dry-run on profile %q before confirming.", profile)
		}
		return withHint(err, "Nothing was deleted. Review the clicks named by the server before previewing the update again on profile %q.", profile)
	}
	if remaining := clickDeleteRemainingIDs(apiErr, originalIDs); len(remaining) > 0 {
		return withHint(err, "On profile %q, preview only the remaining original clicks with `--ids %s --dry-run`. If one was removed concurrently, check which of these IDs still exist before retrying.", profile, strings.Join(remaining, ","))
	}
	return updateRequestError(err, clickDeleteRecoveryHint(profile, originalIDs))
}

func clickDeleteRecoveryHint(profile string, originalIDs []string) string {
	return fmt.Sprintf("Some clicks may already have been deleted. On profile %q, check which original IDs still exist (%s), then preview only those IDs with `--ids ... --dry-run`.", profile, strings.Join(originalIDs, ","))
}

// A partial write must name exactly the unprocessed suffix of the original preview.
func clickDeleteRemainingIDs(err *api.APIError, originalIDs []string) []string {
	if err == nil || err.Status != 500 || err.Code != "write_committed" {
		return nil
	}
	details, _ := err.Raw["details"].(map[string]interface{})
	remaining, _ := details["remaining_click_ids"].([]interface{})
	if len(remaining) == 0 || len(remaining) > len(originalIDs) {
		return nil
	}
	suffix := originalIDs[len(originalIDs)-len(remaining):]
	for i, raw := range remaining {
		if text, ok := raw.(string); !ok || text != suffix[i] {
			return nil
		}
	}
	return suffix
}

func newClickDeleteCmd() *cobra.Command {
	cmd := &cobra.Command{
		Use:   "delete [click-id]",
		Short: "Delete test clicks with their conversions and goal outcomes",
		Long: "Deletes clicks of the account, each with every visit, its conversions and its goal\n" +
			"outcomes, so reports stop counting them: test clicks, for instance. Name the clicks by\n" +
			"id (one, or --ids for several), or select them with a window (--period, or --time-from and --time-to) and at least\n" +
			"one of `click list`'s filters (--aff-campaign-id, --ip, --keyword, ...). A filter selects\n" +
			"a click when any of its visits matches, and the whole click goes. At most 500 clicks a run.\n\n" +
			"It lists the clicks first (POST /clicks/delete?dry_run=1) with what goes with them,\n" +
			"then asks (--force skips the question; --dry-run stops after the list). By filter, the\n" +
			"server deletes only the click IDs shown in that preview. To act on a list you\n" +
			"were shown earlier, use --ids and the profile you used for the preview. A filter\n" +
			"invocation makes a fresh selection.\n\n" +
			"Conversion rows stay, marked deleted, as `conversion delete-subids` leaves them; a\n" +
			"customer's revenue from them is voided. Pending deliveries stop. Postbacks that\n" +
			"may have reached their destination get a retraction record.\n" +
			"Delivery requires a configured correction URL. A click\n" +
			"an app install is attributed to is refused. It cannot be undone.\n\n" +
			"Needs a role that may delete subids, and a key with conversions:write. Cannot be staged.",
		Example: "  p202 click delete --ids 940001,940002 --dry-run\n" +
			"  p202 click delete --period today --ip 203.0.113.9 --dry-run\n" +
			"  p202 click delete --time-from 2026-12-01 --time-to 2026-12-02 --aff-campaign-id 12 --keyword test --force",
		Args: func(cmd *cobra.Command, args []string) error {
			if len(args) > 1 {
				return validationError("click delete takes one click id, got %d", len(args)).
					WithHint("Name several with --ids, e.g. --ids %s,%s.", args[0], args[1])
			}
			return nil
		},
		RunE: runClickDelete,
	}
	addReportFilters(cmd)
	cmd.Flags().String("click_lead", "", "Filter: 0=clicks only, 1=conversions only")
	enumFlag(cmd, "click_lead", newEnum(binaryValues))
	cmd.Flags().String("click_bot", "", "Filter: 0=human, 1=bot")
	enumFlag(cmd, "click_bot", newEnum(binaryValues))
	cmd.Flags().String("filter_reason", "", "Filter: filtered clicks by why ({values})")
	enumFlag(cmd, "filter_reason", newEnum(clickFilterReasons))
	cmd.Flags().String("ids", "", "Comma-separated click ids to delete, at most 500")
	cmd.Flags().Bool("dry-run", false, "List the clicks and what would go with them, and delete nothing")
	cmd.Flags().BoolP("force", "f", false, "Delete without asking (by filter, the previewed selection is still checked)")
	return cmd
}

func init() {
	clickCmd.AddCommand(newClickDeleteCmd())
}
