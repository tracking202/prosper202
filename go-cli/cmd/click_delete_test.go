package cmd

import (
	"strings"
	"testing"

	"p202/internal/api"
	"p202/internal/config"
)

const clickDeleteSelectionHash = "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef"

const clickDeleteCheck = `{"data":{"dry_run":true,"mode":"filter","matching":2,"through_click_id":940007,"selection_hash":"` + clickDeleteSelectionHash + `",
  "clicks":[{"click_id":940003,"aff_campaign_id":12,"click_time":1,"click_lead":1,"visits":1,"conversions":1,"goal_outcomes":2},
            {"click_id":940007,"aff_campaign_id":12,"click_time":2,"click_lead":0,"visits":2,"conversions":0,"goal_outcomes":0}],
  "would_delete":{"clicks":2,"visits":3,"conversions":1,"revenue_events_voided":1,"goal_outcomes":3,"goal_outcomes_live":2,
    "goal_events":2,"goal_progress":1,"goal_subjects":1,"purlink_goal_subjects":0,"postbacks_unsent_cancelled":1,"postbacks_may_have_been_sent":1,
    "rows":{"202_clicks":3}},
  "kept":{},"note":"n"}}`

const clickDeleteDoneAnswer = `{"data":{"dry_run":false,"mode":"filter","matching":2,"through_click_id":940007,
  "deleted":{"clicks_deleted":2,"already_gone":0,"conversions":1,"goal_outcomes":3,"goal_events":2,"goal_progress":1,"goal_subjects":1,"purlink_goal_subjects":0,"rows":{"202_clicks":3}},
  "kept":{},"note":"n"}}`

func clickDeleteResponder(write func() (int, string)) func(updateRequest) (int, string) {
	return func(r updateRequest) (int, string) {
		if r.dryRun() {
			return 200, clickDeleteCheck
		}
		return write()
	}
}

var clickDeleteFilterArgs = []string{"click", "delete", "--period", "today", "--ip", "203.0.113.9", "--aff-campaign-id", "12"}

func explicitClickDeleteAnswer(answer string) string {
	return strings.NewReplacer(`"mode":"filter"`, `"mode":"click_ids"`, `"through_click_id":940007,`, "").Replace(answer)
}

func TestClickDeleteByFilterListsThenDeletesWhatTheListCounted(t *testing.T) {
	seen := updateServer(t, clickDeleteResponder(func() (int, string) { return 200, clickDeleteDoneAnswer }))

	_, stderr, err := executeCommand(append(clickDeleteFilterArgs, "--force")...)
	if err != nil {
		t.Fatalf("click delete: %v\n%s", err, stderr)
	}
	if len(*seen) != 2 {
		t.Fatalf("requests = %+v, want the check then the delete", *seen)
	}
	check, del := (*seen)[0], (*seen)[1]
	if check.Method != "POST" || check.Path != "/clicks/delete" || !check.dryRun() {
		t.Errorf("check = %s %s?%s, want POST /clicks/delete?dry_run=1", check.Method, check.Path, check.Query)
	}
	if del.Path != "/clicks/delete" || del.Query != "" {
		t.Errorf("delete = %s?%s, want POST /clicks/delete with no query", del.Path, del.Query)
	}
	for _, r := range []updateRequest{check, del} {
		filter, ok := r.Body["filter"].(map[string]interface{})
		if !ok || filter["period"] != "today" || filter["ip"] != "203.0.113.9" || filter["aff_campaign_id"] != "12" || len(filter) != 3 {
			t.Errorf("body = %v, want the filter as given and nothing else in it", r.Body)
		}
		if _, ok := r.Body["click_ids"]; ok {
			t.Errorf("body = %v: a filter delete sends no click_ids", r.Body)
		}
	}
	if _, ok := check.Body["expect_clicks"]; ok {
		t.Errorf("the check sent expect_clicks: %v", check.Body)
	}
	if del.Body["expect_clicks"] != float64(2) || del.Body["through_click_id"] != float64(940007) || del.Body["selection_hash"] != clickDeleteSelectionHash {
		t.Errorf("delete = %v, want the check's matching, through_click_id and selection_hash", del.Body)
	}
	if !strings.Contains(stderr, "Deleted 2 click(s) with 1 conversion(s)") {
		t.Errorf("stderr should say what was deleted: %s", stderr)
	}
}

func TestClickDeleteByIdsSendsTheIdsAndNoCount(t *testing.T) {
	seen := updateServer(t, func(r updateRequest) (int, string) {
		if r.dryRun() {
			return 200, explicitClickDeleteAnswer(clickDeleteCheck)
		}
		return 200, explicitClickDeleteAnswer(clickDeleteDoneAnswer)
	})
	if _, stderr, err := executeCommand("click", "delete", "--ids", "940007, 940003", "--force", "--json"); err != nil {
		t.Fatalf("click delete --ids: %v\n%s", err, stderr)
	}
	if len(*seen) != 2 {
		t.Fatalf("requests = %+v", *seen)
	}
	for _, r := range *seen {
		ids, _ := r.Body["click_ids"].([]interface{})
		if len(ids) != 2 || ids[0] != float64(940007) || ids[1] != float64(940003) {
			t.Errorf("body = %v, want click_ids [940007, 940003] as numbers", r.Body)
		}
		for _, k := range []string{"filter", "expect_clicks", "through_click_id", "selection_hash"} {
			if _, ok := r.Body[k]; ok {
				t.Errorf("body = %v: an id delete sends no %s", r.Body, k)
			}
		}
	}
}

func TestClickDeleteDryRunSendsOnlyTheCheckAndSaysWhatWouldGo(t *testing.T) {
	seen := updateServer(t, clickDeleteResponder(func() (int, string) { return 200, clickDeleteDoneAnswer }))
	stdout, stderr, err := executeCommand(append(clickDeleteFilterArgs, "--dry-run")...)
	if err != nil {
		t.Fatalf("click delete --dry-run: %v", err)
	}
	if len(*seen) != 1 || !(*seen)[0].dryRun() {
		t.Fatalf("requests = %+v, want only the check", *seen)
	}
	for _, want := range []string{"2 click(s) (3 visit(s)) with 1 conversion(s) and 2 goal outcome(s)", "1 customer revenue event(s)",
		"1 postback(s) that may have reached their destination", "1 pending postback delivery attempt(s) are cancelled", "Nothing was deleted"} {
		if !strings.Contains(stderr, want) {
			t.Errorf("stderr lacks %q: %s", want, stderr)
		}
	}
	if !strings.Contains(stdout, "940007") {
		t.Errorf("stdout should list the clicks: %s", stdout)
	}
}

func TestClickDeletePreviewDisplaysExactIDs(t *testing.T) {
	const wideID = "9007199254740993"
	for _, mode := range []string{"", "--json", "--quiet", "--csv", "--ndjson"} {
		t.Run(mode, func(t *testing.T) {
			seen := updateServer(t, func(r updateRequest) (int, string) {
				return 200, strings.ReplaceAll(clickDeleteCheck, "940007", wideID)
			})
			args := append(append([]string{}, clickDeleteFilterArgs...), "--dry-run")
			if mode != "" {
				args = append(args, mode)
			}
			stdout, _, err := executeCommand(args...)
			if err != nil || !strings.Contains(stdout, wideID) || strings.Contains(stdout, "9007199254740992") {
				t.Fatalf("preview = %q, error = %v, want exact ID %s", stdout, err, wideID)
			}
			if len(*seen) != 1 || !(*seen)[0].dryRun() {
				t.Fatalf("requests = %+v, want only the check", *seen)
			}
		})
	}
}

func TestClickDeleteAsksBeforeDeleting(t *testing.T) {
	t.Run("an unanswerable question fails and deletes nothing", func(t *testing.T) {
		seen := updateServer(t, clickDeleteResponder(func() (int, string) { return 200, clickDeleteDoneAnswer }))
		answerPrompts(t, "")
		_, _, err := executeCommand(clickDeleteFilterArgs...)
		if err == nil {
			t.Fatal("with nobody to answer, the delete must fail")
		}
		assertValidationError(t, err)
		if len(*seen) != 1 {
			t.Errorf("requests = %+v, want only the check", *seen)
		}
	})
	t.Run("no cancels and deletes nothing", func(t *testing.T) {
		seen := updateServer(t, clickDeleteResponder(func() (int, string) { return 200, clickDeleteDoneAnswer }))
		answerPrompts(t, "n\n")
		_, stderr, err := executeCommand(clickDeleteFilterArgs...)
		if err != nil {
			t.Fatalf("answering no is not an error: %v", err)
		}
		if len(*seen) != 1 || !strings.Contains(stderr, "Cancelled") || !strings.Contains(stderr, "cannot be undone") {
			t.Errorf("requests = %d, stderr %q", len(*seen), stderr)
		}
	})
	t.Run("yes deletes", func(t *testing.T) {
		seen := updateServer(t, clickDeleteResponder(func() (int, string) { return 200, clickDeleteDoneAnswer }))
		answerPrompts(t, "y\n")
		if _, _, err := executeCommand(clickDeleteFilterArgs...); err != nil {
			t.Fatalf("click delete: %v", err)
		}
		if len(*seen) != 2 {
			t.Errorf("requests = %+v, want the check and the delete", *seen)
		}
	})
}

func TestClickDeleteWithNothingSelectedDeletesNothing(t *testing.T) {
	seen := updateServer(t, func(r updateRequest) (int, string) {
		return 200, `{"data":{"dry_run":true,"mode":"filter","matching":0,"through_click_id":0,"selection_hash":"` + clickDeleteSelectionHash + `","clicks":[],
		  "would_delete":{"clicks":0,"visits":0,"conversions":0,"goal_outcomes_live":0},"kept":{},"note":"n"}}`
	})
	_, stderr, err := executeCommand(append(clickDeleteFilterArgs, "--force")...)
	if err != nil {
		t.Fatalf("no clicks to delete is not an error: %v", err)
	}
	if len(*seen) != 1 || !strings.Contains(stderr, "nothing to delete") {
		t.Errorf("requests = %d, stderr %q", len(*seen), stderr)
	}
}

func TestClickDeleteWhoseSelectionMovedSaysToRunItAgain(t *testing.T) {
	updateServer(t, clickDeleteResponder(func() (int, string) {
		return 409, `{"error":true,"status":409,"message":"The clicks this filter selects changed after they were counted. Nothing was deleted.","details":{"expect_clicks":2,"matching":3,"through_click_id":940007}}`
	}))
	_, _, err := executeCommand(append(clickDeleteFilterArgs, "--force")...)
	if err == nil {
		t.Fatal("a moved selection must fail")
	}
	if code := exitCodeForError(err); code != ExitValidation {
		t.Errorf("exit code = %d, want %d", code, ExitValidation)
	}
	if hint := hintFor(err); !strings.Contains(hint, "nothing was deleted") || !strings.Contains(hint, "preview again with --dry-run") {
		t.Errorf("hint = %q", hint)
	}
}

func TestClickDeleteThatStoppedPartWaySaysWhatToDoNext(t *testing.T) {
	updateServer(t, clickDeleteResponder(func() (int, string) {
		return 500, `{"error":true,"status":500,"message":"Deleting stopped at click 940007: 1 click was deleted before it, with their conversions and goal outcomes, and stay deleted."}`
	}))
	_, _, err := executeCommand(append(clickDeleteFilterArgs, "--force")...)
	if err == nil {
		t.Fatal("a failed delete was reported as done")
	}
	if hint := hintFor(err); !strings.Contains(hint, "which original IDs still exist (940003,940007)") || !strings.Contains(hint, "--ids ... --dry-run") {
		t.Errorf("hint = %q", hint)
	}
}

func TestClickDeleteByIdsPartialFailureAvoidsResendingTheWholeBatch(t *testing.T) {
	seen := updateServer(t, func(r updateRequest) (int, string) {
		if r.dryRun() {
			return 200, explicitClickDeleteAnswer(clickDeleteCheck)
		}
		return 500, `{"error":true,"status":500,"code":"write_committed","message":"Deleting stopped at click 940007; one click was deleted.","details":{"clicks_deleted":1,"remaining_click_ids":["940007"]}}`
	})
	_, _, err := executeCommand("click", "delete", "--ids", "940003,940007", "--force")
	if err == nil || !strings.Contains(hintFor(err), "--ids 940007 --dry-run") {
		t.Fatalf("error = %v, want a failure with guidance to preview the remainder", err)
	}
	if len(*seen) != 2 {
		t.Fatalf("requests = %+v, want a preview and a single attempt", *seen)
	}
}

func TestClickDeleteByFilterRecoveryUsesTheExactRemainingIDs(t *testing.T) {
	const wideID = "9007199254740993"
	seen := updateServer(t, func(r updateRequest) (int, string) {
		if r.dryRun() {
			return 200, strings.ReplaceAll(clickDeleteCheck, "940007", wideID)
		}
		return 500, `{"error":true,"status":500,"code":"write_committed","message":"Deleting stopped after one click.","details":{"clicks_deleted":1,"remaining_click_ids":["` + wideID + `"]}}`
	})
	profile, err := config.LoadProfile()
	if err != nil {
		t.Fatal(err)
	}
	home := t.TempDir()
	setTestHome(t, home)
	writeTestConfigWithProfiles(t, home, "default", map[string]map[string]interface{}{
		"default": {"url": profile.URL, "api_key": profile.APIKey},
		"review":  {"url": profile.URL, "api_key": profile.APIKey},
	})
	_, _, err = executeCommand(append(append([]string{"--profile", "review"}, clickDeleteFilterArgs...), "--force")...)
	if err == nil || !strings.Contains(hintFor(err), `On profile "review"`) || !strings.Contains(hintFor(err), "--ids "+wideID+" --dry-run") {
		t.Fatalf("error = %v, want the precise remaining ID in the preview guidance", err)
	}
	if len(*seen) != 2 {
		t.Fatalf("requests = %+v, want no automatic reattempt", *seen)
	}
}

func TestClickDeleteRefusesAnExecutionReplyThatRepeatsThePreview(t *testing.T) {
	seen := updateServer(t, clickDeleteResponder(func() (int, string) { return 200, clickDeleteCheck }))
	_, _, err := executeCommand(append(clickDeleteFilterArgs, "--force")...)
	if err == nil || exitCodeForError(err) != ExitServer || !strings.Contains(err.Error(), "preview instead of the deletion result") ||
		!strings.Contains(hintFor(err), `On profile "default", check which original IDs still exist (940003,940007)`) {
		t.Fatalf("error = %v, want an ambiguous execution with recovery using the original IDs", err)
	}
	if len(*seen) != 2 {
		t.Fatalf("requests = %+v, want a preview and one execution attempt", *seen)
	}
}

func TestClickDeleteRejectsASubstitutedExplicitPreview(t *testing.T) {
	seen := updateServer(t, func(r updateRequest) (int, string) {
		return 200, explicitClickDeleteAnswer(clickDeleteCheck)
	})
	_, _, err := executeCommand("click", "delete", "--ids", "940003,940008", "--force")
	if err == nil || exitCodeForError(err) != ExitServer || !strings.Contains(err.Error(), "different click IDs") {
		t.Fatalf("error = %v, want an explicit preview mismatch", err)
	}
	if len(*seen) != 1 || !(*seen)[0].dryRun() {
		t.Fatalf("requests = %+v, want only the preview", *seen)
	}
}

func TestClickDeleteRejectsInconsistentCompletion(t *testing.T) {
	for _, change := range [][2]string{
		{`"mode":"filter"`, `"mode":"click_ids"`},
		{`"matching":2`, `"matching":3`},
		{`"clicks_deleted":2`, `"clicks_deleted":1`},
		{`"through_click_id":940007`, `"through_click_id":940008`},
	} {
		t.Run(change[0], func(t *testing.T) {
			seen := updateServer(t, clickDeleteResponder(func() (int, string) {
				return 200, strings.Replace(clickDeleteDoneAnswer, change[0], change[1], 1)
			}))
			_, _, err := executeCommand(append(clickDeleteFilterArgs, "--force")...)
			if err == nil || exitCodeForError(err) != ExitServer || !strings.Contains(hintFor(err), "original IDs still exist (940003,940007)") {
				t.Fatalf("error = %v, want an inconsistent execution with recovery", err)
			}
			if len(*seen) != 2 {
				t.Fatalf("requests = %+v, want no automatic retry", *seen)
			}
		})
	}
}

func TestClickDeleteIgnoresARecoveryListThatIsNotTheOriginalSuffix(t *testing.T) {
	for _, id := range []string{"940003", "9007199254740993"} {
		t.Run(id, func(t *testing.T) {
			seen := updateServer(t, clickDeleteResponder(func() (int, string) {
				return 500, `{"error":true,"status":500,"code":"write_committed","message":"Deleting stopped after one click.","details":{"remaining_click_ids":["` + id + `"]}}`
			}))
			_, _, err := executeCommand(append(clickDeleteFilterArgs, "--force")...)
			if err == nil || !strings.Contains(hintFor(err), "which original IDs still exist (940003,940007)") {
				t.Fatalf("error = %v, want manual verification of the original IDs", err)
			}
			if len(*seen) != 2 {
				t.Fatalf("requests = %+v, want no automatic reattempt", *seen)
			}
		})
	}
}

func TestClickDeleteWithoutAPreviewSelectionHashDoesNotApply(t *testing.T) {
	for _, token := range []string{"", "bad"} {
		t.Run("selection_hash_"+token, func(t *testing.T) {
			seen := updateServer(t, func(r updateRequest) (int, string) {
				return 200, strings.Replace(clickDeleteCheck, clickDeleteSelectionHash, token, 1)
			})
			_, _, err := executeCommand(append(clickDeleteFilterArgs, "--force")...)
			if err == nil || !strings.Contains(err.Error(), "selection_hash") || exitCodeForError(err) != ExitServer {
				t.Fatalf("error = %v, want an unreadable preview", err)
			}
			if len(*seen) != 1 {
				t.Fatalf("requests = %+v, want a single preview", *seen)
			}
		})
	}
}

func TestClickDeleteRefusesBadSelectionsBeforeAnyRequest(t *testing.T) {
	cases := []struct {
		name string
		args []string
		want string
	}{
		{"nothing named", []string{}, "name the clicks to delete"},
		{"no window", []string{"--ip", "203.0.113.9"}, "needs a window"},
		{"only a lower bound", []string{"--ip", "203.0.113.9", "--time-from", "2026-12-01"}, "needs a window"},
		{"only an upper bound", []string{"--ip", "203.0.113.9", "--time-to", "2026-12-01"}, "needs a window"},
		{"all time", []string{"--ip", "203.0.113.9", "--period", "alltime"}, "needs a window"},
		{"only a window", []string{"--period", "today"}, "a filter besides the window"},
		{"invalid text", []string{"--period", "today", "--keyword", "\xff"}, "must be valid UTF-8"},
		{"ids and filters", []string{"--ids", "1,2", "--period", "today", "--ip", "1.2.3.4"}, "not both"},
		{"an id and --ids", []string{"5", "--ids", "6"}, "not both"},
		{"two positional ids", []string{"5", "6"}, "takes one click id"},
		{"not an id", []string{"--ids", "12abc"}, "is not a click id"},
		{"a zero", []string{"0"}, "is not a click id"},
		{"a leading zero", []string{"007"}, "is not a click id"},
		{"an empty item", []string{"--ids", "5,,6"}, "is not a click id"},
		{"a repeat", []string{"--ids", "5,6,5"}, "listed twice"},
		{"too many", []string{"--ids", strings.Repeat("1,", 500) + "1"}, "at most 500"},
	}
	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			seen := updateServer(t, clickDeleteResponder(func() (int, string) { return 200, clickDeleteDoneAnswer }))
			_, _, err := executeCommand(append([]string{"click", "delete", "--force"}, tc.args...)...)
			if err == nil {
				t.Fatalf("%v was accepted", tc.args)
			}
			assertValidationError(t, err)
			if !strings.Contains(err.Error(), tc.want) {
				t.Errorf("err = %q, want it to say %q", err, tc.want)
			}
			if hintFor(err) == "" {
				t.Errorf("err = %q has no hint", err)
			}
			if len(*seen) != 0 {
				t.Errorf("a request was sent: %+v", *seen)
			}
		})
	}
}

func TestClickDeleteIsRefusedStagedAndOnAReadOnlyConnection(t *testing.T) {
	t.Run("staged", func(t *testing.T) {
		seen := updateServer(t, clickDeleteResponder(func() (int, string) { return 200, clickDeleteDoneAnswer }))
		_, _, err := executeCommand(append(clickDeleteFilterArgs, "--force", "--staged")...)
		if err == nil || !strings.Contains(err.Error(), "--staged") {
			t.Fatalf("err = %v, want the staged refusal", err)
		}
		if len(*seen) != 0 {
			t.Errorf("a request was sent: %+v", *seen)
		}
	})
	t.Run("read-only", func(t *testing.T) {
		seen := updateServer(t, clickDeleteResponder(func() (int, string) { return 200, clickDeleteDoneAnswer }))
		api.SetReadOnlyMode(true)
		t.Cleanup(func() { api.SetReadOnlyMode(false) })
		_, _, err := executeCommand(append(clickDeleteFilterArgs, "--force")...)
		if err == nil || !strings.Contains(err.Error(), "read-only") {
			t.Fatalf("err = %v, want the read-only refusal", err)
		}
		if len(*seen) != 0 {
			t.Errorf("a request was sent on a read-only connection: %+v", *seen)
		}
	})
}

func TestClickDeleteAnswerMissingItsCountIsTheServers(t *testing.T) {
	updateServer(t, func(r updateRequest) (int, string) {
		return 200, `{"data":{"dry_run":true,"mode":"filter","through_click_id":940007,"clicks":[]}}`
	})
	_, _, err := executeCommand(append(clickDeleteFilterArgs, "--force")...)
	if err == nil {
		t.Fatal("an answer without matching was taken")
	}
	if code := exitCodeForError(err); code != ExitServer {
		t.Errorf("exit code = %d, want %d (server)", code, ExitServer)
	}
}
