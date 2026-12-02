package cmd

import (
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

// reviewPlanServer records each request and answers by method and path
// (below /api/v3/); a path it has no answer for is a 404.
func reviewPlanServer(t *testing.T, answers map[string]string) *[]goalRequest {
	t.Helper()
	var seen []goalRequest
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		req := goalRequest{Method: r.Method, Path: r.URL.Path, Query: r.URL.RawQuery}
		if data, _ := io.ReadAll(r.Body); len(data) > 0 {
			if err := json.Unmarshal(data, &req.Body); err != nil {
				t.Errorf("request body is not a JSON object: %s", data)
			}
		}
		seen = append(seen, req)
		answer, ok := answers[r.Method+" "+strings.TrimPrefix(r.URL.Path, "/api/v3/")]
		if !ok {
			w.WriteHeader(404)
			w.Write([]byte(`{"error":{"message":"No review plan 9 in this account","category":"not_found"}}`))
			return
		}
		status := 200
		if r.Method == "POST" && strings.HasSuffix(r.URL.Path, "review-plans") {
			status = 201
		}
		w.WriteHeader(status)
		w.Write([]byte(answer))
	}))
	t.Cleanup(srv.Close)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	return &seen
}

func reviewBody(t *testing.T, req goalRequest) string {
	t.Helper()
	out, err := json.Marshal(req.Body)
	if err != nil {
		t.Fatal(err)
	}
	return string(out)
}

func TestReviewPlanCreateBuildsThePlanFromTheQuickFlags(t *testing.T) {
	seen := reviewPlanServer(t, map[string]string{"POST reports/review-plans": `{"data":{"id":3}}`})
	_, _, err := executeCommand("review-plan", "create", "--name", "Monday review", "--target-mode", "cpa", "--target", "40",
		"--monthly-budget", "12000", "--check", "wasted_spend:weekly", "--check", "pacing:weekly", "--idempotency-key", "k1")
	if err != nil {
		t.Fatalf("create: %v", err)
	}
	if len(*seen) != 1 || (*seen)[0].Method != "POST" {
		t.Fatalf("requests = %+v", *seen)
	}
	want := `{"checks":[{"cadence":"weekly","check":"wasted_spend"},{"cadence":"weekly","check":"pacing"}],` +
		`"monthly_budget":12000,"name":"Monday review","target":40,"target_mode":"cpa"}`
	if got := reviewBody(t, (*seen)[0]); got != want {
		t.Errorf("body =\n %s\nwant\n %s", got, want)
	}
}

// The JSON is the base and a quick flag replaces its part: the suggestion's
// draft saved under another name.
func TestReviewPlanCreateTakesTheJSONWithFlagsOnTop(t *testing.T) {
	seen := reviewPlanServer(t, map[string]string{"POST reports/review-plans": `{"data":{"id":3}}`})
	plan := `{"name":"Review plan","target_mode":"roas","target":3,"monthly_budget":null,"checks":[{"check":"wasted_spend","cadence":"weekly"}]}`
	if _, _, err := executeCommand("review-plan", "create", "--plan", plan, "--name", "Mine", "--check", "wasted_spend:monthly"); err != nil {
		t.Fatalf("create: %v", err)
	}
	want := `{"checks":[{"cadence":"monthly","check":"wasted_spend"}],"monthly_budget":null,"name":"Mine","target":3,"target_mode":"roas"}`
	if got := reviewBody(t, (*seen)[0]); got != want {
		t.Errorf("body = %s, want %s", got, want)
	}
}

// An update by quick flag reads the plan, keeps only what a body takes
// (each check's id and settings, not its schedule or where it is done),
// and changes only the named parts.
func TestReviewPlanUpdateChangesOnlyItsPart(t *testing.T) {
	current := `{"data":{"id":3,"name":"Weekly","target_mode":"cpa","target":40.0,"monthly_budget":null,"created_at":1,"updated_at":2,` +
		`"checks":[{"id":11,"check":"wasted_spend","cadence":"weekly","position":0,"lookback_days":14,"cut_multiple":2.5,"next_run_at":5,"title":"Wasted spend","where":{"page":"x"}},` +
		`{"id":12,"check":"hours_of_day","cadence":"monthly","position":1,"lookback_days":null,"next_run_at":6}]}}`
	seen := reviewPlanServer(t, map[string]string{
		"GET reports/review-plans/3": current,
		"PUT reports/review-plans/3": `{"data":{"id":3}}`,
	})
	_, _, err := executeCommand("review-plan", "update", "3", "--target", "35", "--monthly-budget", "9000",
		"--check", "pacing:weekly", "--check", "wasted_spend:monthly", "--remove-check", "hours_of_day")
	if err != nil {
		t.Fatalf("update: %v", err)
	}
	if len(*seen) != 2 || (*seen)[1].Method != "PUT" {
		t.Fatalf("requests = %+v", *seen)
	}
	want := `{"checks":[{"cadence":"monthly","check":"wasted_spend","cut_multiple":2.5,"id":11,"lookback_days":14},` +
		`{"cadence":"weekly","check":"pacing"}],"monthly_budget":9000,"name":"Weekly","target":35,"target_mode":"cpa"}`
	if got := reviewBody(t, (*seen)[1]); got != want {
		t.Errorf("body =\n %s\nwant\n %s", got, want)
	}
}

func TestReviewPlanSuggestSendsTheAnswersAndSavesTheDraft(t *testing.T) {
	seen := reviewPlanServer(t, map[string]string{
		"GET reports/review-plans/suggest": `{"data":{"checks":[],"draft":{"name":"Review plan","target_mode":"cpa","target":40,"monthly_budget":12000,"checks":[{"check":"pacing","cadence":"weekly"}]}}}`,
		"POST reports/review-plans":        `{"data":{"id":4}}`,
	})
	if _, _, err := executeCommand("review-plan", "suggest", "--target", "40", "--from-data", "--problems", "waste,pacing",
		"--save", "--name", "Monday review"); err != nil {
		t.Fatalf("suggest --save: %v", err)
	}
	if len(*seen) != 2 {
		t.Fatalf("requests = %+v", *seen)
	}
	if q := (*seen)[0].Query; q != "from_data=1&problems=waste%2Cpacing&target=40" {
		t.Errorf("query = %s", q)
	}
	want := `{"checks":[{"cadence":"weekly","check":"pacing"}],"monthly_budget":12000,"name":"Monday review","target":40,"target_mode":"cpa"}`
	if got := reviewBody(t, (*seen)[1]); got != want {
		t.Errorf("saved = %s, want %s", got, want)
	}
}

func TestReviewPlanSuggestWithNoTargetSavesNothing(t *testing.T) {
	seen := reviewPlanServer(t, map[string]string{"GET reports/review-plans/suggest": `{"data":{"checks":[],"draft":null}}`})
	_, _, err := executeCommand("review-plan", "suggest", "--budget", "5000", "--save")
	if err == nil || exitCodeForError(err) != ExitValidation || !strings.Contains(hintFor(err), "--target") {
		t.Fatalf("err = %v, hint %q", err, hintFor(err))
	}
	if len(*seen) != 1 {
		t.Errorf("requests = %+v, want the suggestion only", *seen)
	}
}

func TestReviewPlanRunAndRunsSendTheCheck(t *testing.T) {
	seen := reviewPlanServer(t, map[string]string{
		"POST reports/review-plans/3/run": `{"data":[]}`,
		"GET reports/review-plans/3/runs": `{"data":[]}`,
	})
	if _, _, err := executeCommand("review-plan", "run", "3", "--check-id", "11"); err != nil {
		t.Fatal(err)
	}
	if _, _, err := executeCommand("review-plan", "runs", "3", "--check-id", "11", "--limit", "5"); err != nil {
		t.Fatal(err)
	}
	if got := reviewBody(t, (*seen)[0]); got != `{"check_id":11}` {
		t.Errorf("run body = %s", got)
	}
	if q := (*seen)[1].Query; q != "check_id=11&limit=5" {
		t.Errorf("runs query = %s", q)
	}
}

func TestReviewPlanNotFoundNamesTheList(t *testing.T) {
	reviewPlanServer(t, map[string]string{})
	_, _, err := executeCommand("review-plan", "get", "9")
	if err == nil || !strings.Contains(hintFor(err), "p202 review-plan list") {
		t.Fatalf("err = %v, hint %q", err, hintFor(err))
	}
}

func TestReviewPlanRefusesBadInputBeforeAnyRequest(t *testing.T) {
	// No server configured: each must fail on its flags.
	setTestHome(t, t.TempDir())
	cases := []struct {
		args []string
		want string
	}{
		{[]string{"review-plan", "create"}, "no plan given"},
		{[]string{"review-plan", "create", "--name", "X", "--target-mode", "cpa", "--target", "40"}, "no checks"},
		{[]string{"review-plan", "create", "--check", "wasted_spend"}, "<check>:<cadence>"},
		{[]string{"review-plan", "create", "--check", "wasted_spend:daily"}, "cadence must be one of"},
		{[]string{"review-plan", "create", "--check", "pacing:weekly", "--check", "pacing:monthly"}, "twice"},
		{[]string{"review-plan", "create", "--target", "40abc", "--check", "pacing:weekly"}, "--target must be a number"},
		{[]string{"review-plan", "create", "--target", "NaN", "--check", "pacing:weekly"}, "--target must be a number"},
		{[]string{"review-plan", "create", "--target-mode", "cpc"}, "--target-mode must be one of"},
		{[]string{"review-plan", "create", "--plan", `{"name":"a"}{"name":"b"}`}, "more than one JSON value"},
		{[]string{"review-plan", "create", "--plan", `{"name":"a","name":"b"}`}, "gives name twice"},
		{[]string{"review-plan", "create", "--plan", `[1]`}, "not a JSON object"},
		{[]string{"review-plan", "create", "--plan", `{}`, "--file", "x.json"}, "mutually exclusive"},
		{[]string{"review-plan", "create", "--remove-check", "pacing"}, "--remove-check changes a saved plan"},
		{[]string{"review-plan", "update", "3"}, "no fields specified"},
		{[]string{"review-plan", "update", "3", "--plan", `{}`, "--name", "X"}, "exclusive"},
		{[]string{"review-plan", "update", "abc", "--name", "X"}, "must be a numeric value"},
		{[]string{"review-plan", "update", "3", "--monthly-budget", "5", "--no-monthly-budget"}, "mutually exclusive"},
		{[]string{"review-plan", "run", "3", "--check-id", "0"}, "--check-id must be"},
		{[]string{"review-plan", "runs", "3", "--limit", "5x"}, "--limit must be"},
		{[]string{"review-plan", "suggest", "--name", "X"}, "--save"},
		{[]string{"review-plan", "suggest", "--problems", "waste,boredom"}, "--problems"},
		{[]string{"review-plan", "suggest", "--year", "next"}, "--year must be a whole number"},
		{[]string{"review-plan", "suggest", "--year", "2101"}, "--year must be a whole number from 2000 to 2100"},
		{[]string{"review-plan", "suggest", "--year", "1999"}, "--year must be a whole number from 2000 to 2100"},
		{[]string{"review-plan", "suggest", "--other-channels", "51"}, "--other-channels must be a whole number from 0 to 50"},
		{[]string{"review-plan", "suggest", "--other-channels", "-1"}, "--other-channels must be a whole number from 0 to 50"},
		{[]string{"review-plan", "runs", "3", "--limit", "501"}, "--limit must be a whole number from 1 to 500"},
		{[]string{"review-plan", "runs", "3", "--limit", "0"}, "--limit must be a whole number from 1 to 500"},
		{[]string{"review-plan", "get"}, "accepts 1 arg"},
	}
	for _, c := range cases {
		_, _, err := executeCommand(c.args...)
		if err == nil || !strings.Contains(err.Error(), c.want) {
			t.Errorf("%q: err = %v, want %q", c.args, err, c.want)
			continue
		}
		if code := exitCodeForError(err); code != ExitValidation {
			t.Errorf("%q: exit %d, want %d (validation)", c.args, code, ExitValidation)
		}
	}
}
