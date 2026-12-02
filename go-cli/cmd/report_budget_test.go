package cmd

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"net/url"
	"strings"
	"sync"
	"testing"
)

// budgetServer advertises the budget curves (or not) and answers every other
// request with respond, recording each request's path and query.
func budgetServer(t *testing.T, advertise bool, respond func(path string, q url.Values) (int, string)) func() []recordedRequest {
	t.Helper()
	var mu sync.Mutex
	var got []recordedRequest
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch {
		case strings.HasSuffix(r.URL.Path, "/capabilities"):
			features := `"staged_writes":true`
			if advertise {
				features += `,"report_budget_curves":{"group_by":["ppc_account","campaign","ppc_network"]}`
			}
			_, _ = w.Write([]byte(`{"data":{"features":{` + features + `}}}`))
			return
		case strings.HasSuffix(r.URL.Path, "/versions"):
			_, _ = w.Write([]byte(`{"data":{"current":"v3","supported":["v3"]}}`))
			return
		}
		mu.Lock()
		got = append(got, recordedRequest{path: strings.TrimPrefix(r.URL.Path, "/api/v3/"), query: r.URL.Query()})
		mu.Unlock()
		status, body := respond(r.URL.Path, r.URL.Query())
		w.WriteHeader(status)
		_, _ = w.Write([]byte(body))
	}))
	t.Cleanup(srv.Close)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	return func() []recordedRequest {
		mu.Lock()
		defer mu.Unlock()
		return append([]recordedRequest(nil), got...)
	}
}

const budgetBody = `{"verdict":"move","goal":"revenue","goal_asked":"revenue","group_by":"ppc_account",
 "window":{"from":"2025-11-02","to":"2025-12-13","days":42,"recent_days":7},
 "step":0.2,"budget":1350,"current_budget":1350,"held_budget":0,"moved":104,
 "move_from":["Brand"],"move_to":["Generic"],"outcome_now":4200,"gain":61.25,"gain_low":12.5,"gain_high":110,
 "gain_at_best_split":140,"chance_better":0.93,"steps_to_best_split":3,"marginal_spread":0.8,"curves_fitted":2,
 "data":[
  {"id":7,"name":"Generic","state":"fit","note":null,"spend":15960,"outcome":52000,"spend_days":42,"today":380,"new":484,"change":0.27,
   "range_low":2.1,"range_high":3.4,"best_split":700,"marginal":2.6,"bend":0.85,"falls_off":"slowly","own_data_share":0.8,
   "returns":[{"change":0,"spend":380,"expected":1240,"low":1100,"high":1400}]},
  {"id":8,"name":"Brand","state":"fit","note":null,"spend":21840,"outcome":80000,"spend_days":42,"today":520,"new":416,"change":-0.2,
   "range_low":0.4,"range_high":0.9,"best_split":300,"marginal":0.6,"bend":0.2,"falls_off":"fast","own_data_share":0.9,
   "returns":[{"change":0,"spend":520,"expected":1900,"low":1800,"high":2000}]},
  {"id":9,"name":"PMax","state":"held","note":"few_spend_days","spend":900,"outcome":10,"spend_days":4,"today":450,"new":450,"change":0,
   "range_low":null,"range_high":null,"best_split":null,"marginal":null,"bend":null,"falls_off":null,"own_data_share":null,"returns":[]}],
 "left_out":{"groups":2,"spend":120.5,"more":false},
 "timezone":"America/New_York","currency":"USD","other_currencies":[]}`

func budgetAnswers(body string) func(string, url.Values) (int, string) {
	return func(path string, q url.Values) (int, string) { return 200, body }
}

// Every flag reaches the query as the server names it, and --json passes the
// answer on as the server sent it.
func TestReportBudgetSendsItsFlagsAndPassesTheAnswerOn(t *testing.T) {
	requests := budgetServer(t, true, budgetAnswers(budgetBody))
	stdout, stderr, err := executeCommand("report", "budget", "--group-by", "Campaign", "--goal", "conversions",
		"--step", "0.1", "--budget", "2500.50", "--period", "last30", "--ppc-network-id", "4", "--json")
	if err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	reqs := requests()
	if len(reqs) != 1 || reqs[0].path != "reports/budget-curves" {
		t.Fatalf("want one GET reports/budget-curves, got %v", reqs)
	}
	q := reqs[0].query
	want := map[string]string{"group_by": "campaign", "goal": "conversions", "step": "0.1", "budget": "2500.50",
		"period": "last30", "ppc_network_id": "4"}
	for k, v := range want {
		if q.Get(k) != v {
			t.Errorf("query %s = %q, want %q (%v)", k, q.Get(k), v, q)
		}
	}
	var answer map[string]interface{}
	if err := json.Unmarshal([]byte(stdout), &answer); err != nil {
		t.Fatalf("--json prints the answer: %v\n%s", err, stdout)
	}
	rows, _ := answer["data"].([]interface{})
	first, _ := rows[0].(map[string]interface{})
	if answer["chance_better"] == nil || first["returns"] == nil || stderr != "" {
		t.Errorf("--json keeps the whole answer and stderr empty; stderr %q, %s", stderr, stdout)
	}
}

// Without flags nothing but the defaults is asked for: the server picks the window.
func TestReportBudgetSendsNothingItWasNotGiven(t *testing.T) {
	requests := budgetServer(t, true, budgetAnswers(budgetBody))
	if _, stderr, err := executeCommand("report", "budget", "--json"); err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	reqs := requests()
	if len(reqs) != 1 {
		t.Fatalf("want one request, got %v", reqs)
	}
	for _, k := range []string{"group_by", "goal", "step", "budget", "period", "time_from", "time_to"} {
		if reqs[0].query.Has(k) {
			t.Errorf("%s was not given: %v", k, reqs[0].query)
		}
	}
}

// A table keeps the columns of the move, and one note under it says what to
// move where, what it is likely to bring and what was left out.
func TestReportBudgetTableSaysWhatToMove(t *testing.T) {
	budgetServer(t, true, budgetAnswers(budgetBody))
	stdout, stderr, err := executeCommand("report", "budget", "--table")
	if err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	if !strings.Contains(stdout, "Generic") || strings.Contains(stdout, "own_data_share") || strings.Contains(stdout, "returns") {
		t.Errorf("table: the columns of the move only:\n%s", stdout)
	}
	want := "Move 104.00 USD a day from Brand to Generic: likely 61.25 USD more a day after one step (12.50 USD to 110.00 USD), " +
		"93% chance it beats today's split; 3 step(s) reach the best split. From 2025-11-02 to 2025-12-13 (42 days). " +
		"2 smaller source(s), 120.50 USD of spend, are not planned."
	if !strings.Contains(stderr, want) {
		t.Errorf("stderr = %q, want it to contain %q", stderr, want)
	}
}

// --wide shows every column.
func TestReportBudgetWideShowsEveryColumn(t *testing.T) {
	budgetServer(t, true, budgetAnswers(budgetBody))
	stdout, stderr, err := executeCommand("report", "budget", "--table", "--wide")
	if err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	if !strings.Contains(stdout, "own_data_share") && !strings.Contains(strings.ToLower(stdout), "own data share") {
		t.Errorf("--wide shows every column:\n%s", stdout)
	}
}

// Each verdict reads as itself, and a conversions fallback says so.
func TestReportBudgetNoteForEachVerdict(t *testing.T) {
	base := budgetAnswer{Goal: "revenue", GoalAsked: "revenue", Currency: "USD"}
	base.Window.From, base.Window.To, base.Window.Days = "2025-11-02", "2025-12-13", 42
	half := json.Number("0.41")

	keep := base
	keep.Verdict, keep.ChanceBetter = "keep", &half
	if n := budgetSummaryNote(keep); !strings.HasPrefix(n, "Keep your budget where it is") || !strings.Contains(n, "41% chance") {
		t.Errorf("keep: %q", n)
	}
	none := base
	none.Verdict = "no_spend"
	if n := budgetSummaryNote(none); n != "No spend from 2025-11-02 to 2025-12-13, so there is no budget to move." {
		t.Errorf("no_spend: %q", n)
	}
	few := base
	few.Verdict, few.Goal, few.GoalAsked = "not_enough", "conversions", "revenue"
	if n := budgetSummaryNote(few); !strings.HasPrefix(n, "Not enough to compare yet") || !strings.Contains(n, "plans conversions") {
		t.Errorf("not_enough: %q", n)
	}
	gain := json.Number("2.5")
	conv := base
	conv.Verdict, conv.Goal, conv.GoalAsked, conv.Gain = "move", "conversions", "conversions", &gain
	conv.MoveFrom, conv.MoveTo = []string{"A", "B", "C"}, []string{"D"}
	if n := budgetSummaryNote(conv); !strings.Contains(n, "from 3 sources to D") || !strings.Contains(n, "likely 2.5 conversions more") || strings.Contains(n, "plans conversions") {
		t.Errorf("move in conversions: %q", n)
	}
	spend := json.Number("480")
	cut := keep
	cut.LeftOut.Groups, cut.LeftOut.Spend, cut.LeftOut.More = 480, &spend, true
	if n := budgetSummaryNote(cut); !strings.Contains(n, "at least 480 smaller source(s), at least 480.00 USD of spend") {
		t.Errorf("left_out past the first 500 is a lower bound: %q", n)
	}
	cut.LeftOut.More = false
	if n := budgetSummaryNote(cut); strings.Contains(n, "at least") || !strings.Contains(n, "480 smaller source(s), 480.00 USD") {
		t.Errorf("left_out read whole is exact: %q", n)
	}
}

// A budget other than today's total is said as such, and one raised to the held spend says so.
func TestReportBudgetNoteSaysTheBudgetPlanned(t *testing.T) {
	base := budgetAnswer{Goal: "revenue", GoalAsked: "revenue", Currency: "USD"}
	base.Window.From, base.Window.To, base.Window.Days = "2025-11-02", "2025-12-13", 42
	now, planned, asked, moved := json.Number("200"), json.Number("400"), json.Number("50"), json.Number("30")
	move := base
	move.Verdict, move.CurrentBudget, move.Budget, move.BudgetAsked, move.Moved = "move", &now, &planned, &planned, &moved
	move.MoveFrom, move.MoveTo = []string{"A"}, []string{"B"}
	if n := budgetSummaryNote(move); !strings.HasPrefix(n, "At 400.00 USD a day, move 30.00 USD a day of it from A to B, against today's shares") {
		t.Errorf("move at a budget: %q", n)
	}
	keep := move
	keep.Verdict = "keep"
	if n := budgetSummaryNote(keep); !strings.HasPrefix(n, "Split 400.00 USD a day in today's shares") {
		t.Errorf("keep at a budget: %q", n)
	}
	same := keep
	same.Budget = &now
	if n := budgetSummaryNote(same); !strings.HasPrefix(n, "Keep your budget where it is") {
		t.Errorf("keep at today's total: %q", n)
	}
	raised := keep
	raised.BudgetAsked = &asked
	if n := budgetSummaryNote(raised); !strings.Contains(n, "The 50.00 USD asked for is less than the sources left as they are spend, so it plans 400.00 USD.") {
		t.Errorf("a budget below the held spend: %q", n)
	}
}

// What the server would refuse is refused before any request, naming the flag.
func TestReportBudgetRefusesWhatItCannotRead(t *testing.T) {
	cases := []struct {
		args []string
		says string
	}{
		{[]string{"--step", "abc"}, "--step"},
		{[]string{"--step", "0.04"}, "--step"},
		{[]string{"--step", "1.5"}, "--step"},
		{[]string{"--step", "20%"}, "--step"},
		{[]string{"--budget", "2000000000"}, "--budget"},
		{[]string{"--step", "1e-1"}, "--step"},
		{[]string{"--budget", "0"}, "--budget"},
		{[]string{"--budget", "$100"}, "--budget"},
		{[]string{"--budget", "1,000"}, "--budget"},
		{[]string{"--budget", "1.1234567"}, "--budget"},
		{[]string{"--group-by", "keyword"}, "group-by"},
		{[]string{"--goal", "profit"}, "goal"},
	}
	for _, c := range cases {
		t.Run(strings.Join(c.args, " "), func(t *testing.T) {
			requests := budgetServer(t, true, budgetAnswers(budgetBody))
			stdout, _, err := executeCommand(append([]string{"report", "budget", "--json"}, c.args...)...)
			if err == nil {
				t.Fatalf("want a refusal, got none: %s", stdout)
			}
			if code := exitCodeForError(err); code != ExitValidation {
				t.Errorf("exit code %d, want %d (validation): %v", code, ExitValidation, err)
			}
			if !strings.Contains(err.Error(), c.says) {
				t.Errorf("the refusal names %s: %v", c.says, err)
			}
			if n := len(requests()); n != 0 {
				t.Errorf("refused before any request, got %d", n)
			}
			if stdout != "" {
				t.Errorf("stdout stays empty on failure: %q", stdout)
			}
		})
	}
}

// The server's 422 comes back as a validation error with the field it named.
func TestReportBudgetPassesTheServersRefusalOn(t *testing.T) {
	budgetServer(t, true, func(string, url.Values) (int, string) {
		return 422, `{"error":{"message":"Validation failed","category":"validation","field_errors":{"period":"the window is 7 days; budget curves need 14 to 90"}}}`
	})
	stdout, _, err := executeCommand("report", "budget", "--period", "last7", "--json")
	if err == nil {
		t.Fatal("want an error")
	}
	if code := exitCodeForError(err); code != ExitValidation {
		t.Errorf("exit code %d, want %d (validation): %v", code, ExitValidation, err)
	}
	if stdout != "" {
		t.Errorf("stdout stays empty on failure: %q", stdout)
	}
}

// A server from before the budget curves answers 404: the hint names the
// upgrade and the command that works there.
func TestReportBudgetOnAServerWithoutIt(t *testing.T) {
	budgetServer(t, false, func(string, url.Values) (int, string) {
		return 404, `{"error":{"message":"Not found"}}`
	})
	_, _, err := executeCommand("report", "budget", "--json")
	if err == nil {
		t.Fatal("want an error")
	}
	if h := hintFor(err); !strings.Contains(h, "1.9.81") || !strings.Contains(h, "report timeseries") {
		t.Errorf("hint = %q", h)
	}
}

// A 404 from a server that has the curves is not an upgrade.
func TestReportBudgetNotFoundOnAServerWithIt(t *testing.T) {
	budgetServer(t, true, func(string, url.Values) (int, string) {
		return 404, `{"error":{"message":"Not found"}}`
	})
	_, _, err := executeCommand("report", "budget", "--json")
	if err == nil {
		t.Fatal("want an error")
	}
	if h := hintFor(err); strings.Contains(h, "1.9.81") {
		t.Errorf("hint = %q", h)
	}
}

// An answer without a verdict is the server's failure, not an empty table.
func TestReportBudgetUnreadableAnswer(t *testing.T) {
	budgetServer(t, true, budgetAnswers(`{"data":[]}`))
	stdout, _, err := executeCommand("report", "budget", "--table")
	if err == nil {
		t.Fatalf("want an error, got %s", stdout)
	}
	if code := exitCodeForError(err); code != ExitServer {
		t.Errorf("exit code %d, want %d (server): %v", code, ExitServer, err)
	}
	if stdout != "" {
		t.Errorf("stdout stays empty on failure: %q", stdout)
	}
}
