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

const budgetBody = `{"advice":"move","ready_in_days":null,"vary_spend_of":null,
 "break_even":{"basis":"return","value":1,"source":"default"},"verdict":"move","goal":"revenue","goal_asked":"revenue","group_by":"ppc_account",
 "window":{"from":"2025-11-02","to":"2025-12-13","days":42,"recent_days":7},
 "step":0.2,"budget":1350,"current_budget":1350,"held_budget":0,"moved":104,
 "move_from":["Brand"],"move_to":["Generic"],"outcome_now":4200,"gain":61.25,"gain_low":12.5,"gain_high":110,
 "gain_at_best_split":140,"chance_better":0.93,"steps_to_best_split":3,"marginal_spread":0.8,"curves_fitted":2,
 "data":[
  {"id":7,"name":"Generic","state":"fit","note":null,"spend":15960,"outcome":52000,"spend_days":42,"today":380,"new":484,"change":0.27,
   "average":3.26,"action":"scale","action_to":570,"break_even_spend":2400,"break_even_seen":"above","chance_pays":0.97,"ready_in_days":null,
   "range_low":2.1,"range_high":3.4,"best_split":700,"marginal":2.6,"bend":0.85,"falls_off":"slowly","own_data_share":0.8,
   "returns":[{"change":0,"spend":380,"expected":1240,"low":1100,"high":1400}]},
  {"id":8,"name":"Brand","state":"fit","note":null,"spend":21840,"outcome":80000,"spend_days":42,"today":520,"new":416,"change":-0.2,
   "average":3.66,"action":"hold","action_to":520,"break_even_spend":431.5,"break_even_seen":"within","chance_pays":0.41,"ready_in_days":null,
   "range_low":0.4,"range_high":0.9,"best_split":300,"marginal":0.6,"bend":0.2,"falls_off":"fast","own_data_share":0.9,
   "returns":[{"change":0,"spend":520,"expected":1900,"low":1800,"high":2000}]},
  {"id":9,"name":"PMax","state":"held","note":"few_spend_days","spend":900,"outcome":10,"spend_days":4,"today":450,"new":450,"change":0,
   "average":0.01,"action":null,"action_to":null,"break_even_spend":null,"break_even_seen":null,"chance_pays":null,"ready_in_days":3,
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

// A table reads as a person reads it: plain headers, money, what to do with
// each source and where it stops paying for itself; one note under it says
// what to move where, what it is likely to bring and what was left out.
func TestReportBudgetTableSaysWhatToMove(t *testing.T) {
	budgetServer(t, true, budgetAnswers(budgetBody))
	stdout, stderr, err := executeCommand("report", "budget", "--table")
	if err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	for _, want := range []string{"Source", "Do", "Now a day", "Next step", "Pays for itself up to", "Each $100 so far brought",
		"Next $100 brings", "Raise to $570.00", "Hold", "$380.00", "$484.00 (+27%)", "$431.50 a day", "More than it has spent",
		"$326.00", "$260.00", "Ready after 3 more days of spend"} {
		if !strings.Contains(stdout, want) {
			t.Errorf("table lacks %q:\n%s", want, stdout)
		}
	}
	for _, raw := range []string{"own_data_share", "returns", "marginal", "action_to", "0.27"} {
		if strings.Contains(stdout, raw) {
			t.Errorf("table shows the raw %q:\n%s", raw, stdout)
		}
	}
	want := "Move $104.00 a day from Brand to Generic: likely $61.25 more a day after one step ($12.50 to $110.00), " +
		"93% chance it beats today's split; 3 steps reach the best split. From 2025-11-02 to 2025-12-13 (42 days). " +
		"2 smaller sources, $120.50 of spend, are not planned."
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
	if n := budgetSummaryNote(none); !strings.HasPrefix(n, "No spend from 2025-11-02 to 2025-12-13, so there is no budget to move.") ||
		!strings.Contains(n, "`p202 click update-cpc`") || !strings.Contains(n, "`p202 spend import`") {
		t.Errorf("no_spend names how to record spend: %q", n)
	}
	idle := none
	idle.Data = []budgetRow{{Name: "A"}}
	if n := budgetSummaryNote(idle); !strings.HasPrefix(n, "None of these sources spent in the last 7 days") {
		t.Errorf("no_spend with sources: %q", n)
	}
	few := base
	few.Verdict, few.Goal, few.GoalAsked = "not_enough", "conversions", "revenue"
	if n := budgetSummaryNote(few); !strings.HasPrefix(n, "Not enough to read a curve yet") || !strings.Contains(n, "plans conversions") {
		t.Errorf("not_enough: %q", n)
	}
	few.OtherCurrencies = []interface{}{map[string]interface{}{"currency": "EUR", "conversions": 1.0, "amount": 0.0}}
	if n := budgetSummaryNote(few); !strings.Contains(n, "Nothing had revenue") {
		t.Errorf("a sale in euros refunded in full is no revenue: %q", n)
	}
	few.OtherCurrencies = append(few.OtherCurrencies, map[string]interface{}{"currency": "GBP", "conversions": 1.0, "amount": 4.0})
	if n := budgetSummaryNote(few); strings.Contains(n, "Nothing had revenue") || !strings.Contains(n, "Revenue is in more than one currency") {
		t.Errorf("revenue in two currencies is not none: %q", n)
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
	if n := budgetSummaryNote(cut); !strings.Contains(n, "at least 480 smaller sources, at least $480.00 of spend, are not planned") {
		t.Errorf("left_out past the first 500 is a lower bound: %q", n)
	}
	cut.LeftOut.More = false
	if n := budgetSummaryNote(cut); strings.Contains(n, "at least") || !strings.Contains(n, "480 smaller sources, $480.00") {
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
	if n := budgetSummaryNote(move); !strings.HasPrefix(n, "At $400.00 a day, move $30.00 a day of it from A to B, against today's shares") {
		t.Errorf("move at a budget: %q", n)
	}
	keep := move
	keep.Verdict = "keep"
	if n := budgetSummaryNote(keep); !strings.HasPrefix(n, "Split $400.00 a day in today's shares") {
		t.Errorf("keep at a budget: %q", n)
	}
	same := keep
	same.Budget = &now
	if n := budgetSummaryNote(same); !strings.HasPrefix(n, "Keep your budget where it is") {
		t.Errorf("keep at today's total: %q", n)
	}
	raised := keep
	raised.BudgetAsked = &asked
	if n := budgetSummaryNote(raised); !strings.Contains(n, "The $50.00 asked for is less than the sources left as they are spend, so it plans $400.00.") {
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

// Each advice reads as the one thing to do first, naming the sources and the break-even.
func TestReportBudgetNoteForEachAdvice(t *testing.T) {
	base := budgetAnswer{Goal: "revenue", GoalAsked: "revenue", Currency: "USD", Verdict: "keep"}
	base.Window.From, base.Window.To, base.Window.Days = "2025-11-02", "2025-12-13", 42
	one, forty := json.Number("1"), json.Number("40")
	base.BreakEven.Basis, base.BreakEven.Value = "return", &one
	scale, cut, hold := "scale", "cut", "hold"
	rows := []budgetRow{{Name: "Meta", Action: &scale}, {Name: "Brand", Action: &cut}, {Name: "Search", Action: &hold}}

	adjust := base
	adjust.Advice, adjust.Data = "adjust", rows
	if n := budgetSummaryNote(adjust); !strings.HasPrefix(n, "Raise Meta; cut Brand to the amounts under Do") ||
		!strings.Contains(n, "brings back at least $1.00") {
		t.Errorf("adjust: %q", n)
	}
	less := base
	less.Advice = "spend_less"
	if n := budgetSummaryNote(less); !strings.HasPrefix(n, "Spend less: at today's spend no source's next dollar brings back $1.00") {
		t.Errorf("spend_less: %q", n)
	}
	lessConv := less
	lessConv.Goal, lessConv.GoalAsked, lessConv.BreakEven.Basis, lessConv.BreakEven.Value = "conversions", "conversions", "cost_per_conversion", &forty
	if n := budgetSummaryNote(lessConv); !strings.Contains(n, "next conversion costs more than $40.00") {
		t.Errorf("spend_less in conversions: %q", n)
	}
	flat := "Brand"
	vary := base
	vary.Advice, vary.VarySpendOf = "vary_spend", &flat
	if n := budgetSummaryNote(vary); !strings.HasPrefix(n, "Change Brand's budget by about 20% for a week") {
		t.Errorf("vary_spend: %q", n)
	}
	days := 1
	wait := base
	wait.Advice, wait.ReadyInDays = "wait", &days
	if n := budgetSummaryNote(wait); !strings.HasPrefix(n, "Ready after 1 more day of spend") {
		t.Errorf("wait: %q", n)
	}
	days3 := 3
	wait.ReadyInDays = &days3
	if n := budgetSummaryNote(wait); !strings.HasPrefix(n, "Ready after 3 more days of spend") {
		t.Errorf("wait, days: %q", n)
	}
	needs := base
	needs.Advice, needs.Goal, needs.GoalAsked, needs.BreakEven.Basis, needs.BreakEven.Value = "needs_max_cpa", "conversions", "conversions", "cost_per_conversion", nil
	if n := budgetSummaryNote(needs); !strings.HasPrefix(n, "Pass --max-cpa,") {
		t.Errorf("needs_max_cpa: %q", n)
	}
	// A plan that fell back to conversions was asked for revenue, where --max-cpa alone is refused.
	needs.GoalAsked = "revenue"
	if n := budgetSummaryNote(needs); !strings.HasPrefix(n, "Pass --goal conversions --max-cpa,") {
		t.Errorf("needs_max_cpa after a fallback: %q", n)
	}
	moved := json.Number("50")
	move := base
	move.Advice, move.Verdict, move.Moved, move.MoveFrom, move.MoveTo, move.Data = "move", "move", &moved, []string{"Search"}, []string{"Meta"}, rows
	if n := budgetSummaryNote(move); !strings.Contains(n, "Even so, Brand spends past where the next dollar pays for itself") {
		t.Errorf("a move beside a cut: %q", n)
	}
	moveConv := move
	moveConv.Goal, moveConv.GoalAsked, moveConv.BreakEven.Basis, moveConv.BreakEven.Value, moveConv.Data = "conversions", "conversions", "cost_per_conversion", nil, nil
	if n := budgetSummaryNote(moveConv); !strings.Contains(n, "Pass --max-cpa, the most a conversion may cost, to see which sources to raise or cut.") {
		t.Errorf("a move in conversions without a limit: %q", n)
	}
	moveConv.BreakEven.Value = &forty
	if n := budgetSummaryNote(moveConv); strings.Contains(n, "--max-cpa") {
		t.Errorf("a move with a limit asks for none: %q", n)
	}
}

// The break-even flags reach the query as the server names them.
func TestReportBudgetSendsTheBreakEven(t *testing.T) {
	for _, c := range []struct {
		args []string
		key  string
		val  string
	}{
		{[]string{"--break-even", "2.5"}, "break_even", "2.5"},
		{[]string{"--goal", "revenue", "--break-even", "1.25"}, "break_even", "1.25"},
		{[]string{"--goal", "conversions", "--max-cpa", "40"}, "max_cpa", "40"},
	} {
		t.Run(strings.Join(c.args, " "), func(t *testing.T) {
			requests := budgetServer(t, true, budgetAnswers(budgetBody))
			if _, stderr, err := executeCommand(append([]string{"report", "budget", "--json"}, c.args...)...); err != nil {
				t.Fatalf("%v (stderr %q)", err, stderr)
			}
			reqs := requests()
			if len(reqs) != 1 || reqs[0].query.Get(c.key) != c.val {
				t.Errorf("want %s=%s, got %v", c.key, c.val, reqs)
			}
		})
	}
}

// Each break-even flag belongs to one goal; the other goal's flag, or a
// number the server would refuse, is refused before any request with a hint.
func TestReportBudgetRefusesABreakEvenForTheOtherGoal(t *testing.T) {
	for _, c := range []struct {
		args []string
		says string
		hint string
	}{
		{[]string{"--max-cpa", "40"}, "--max-cpa is for --goal conversions", "--goal conversions"},
		{[]string{"--goal", "revenue", "--max-cpa", "40"}, "--max-cpa is for --goal conversions", "--break-even"},
		{[]string{"--goal", "conversions", "--break-even", "2"}, "--break-even is for --goal revenue", "--max-cpa"},
		{[]string{"--break-even", "2x"}, "--break-even", "plain number"},
		{[]string{"--break-even", "0"}, "--break-even", ""},
		{[]string{"--break-even", "1001"}, "--break-even", ""},
		{[]string{"--goal", "conversions", "--max-cpa", "$40"}, "--max-cpa", "plain number"},
		{[]string{"--goal", "conversions", "--max-cpa", "1,000"}, "--max-cpa", ""},
	} {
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
				t.Errorf("the refusal says %q: %v", c.says, err)
			}
			if c.hint != "" && !strings.Contains(hintFor(err), c.hint) {
				t.Errorf("hint %q lacks %q", hintFor(err), c.hint)
			}
			if n := len(requests()); n != 0 || stdout != "" {
				t.Errorf("refused before any request with stdout empty, got %d requests, stdout %q", n, stdout)
			}
		})
	}
}

// --csv keeps the columns of what to do, under the server's own field names.
func TestReportBudgetCSVKeepsWhatToDo(t *testing.T) {
	budgetServer(t, true, budgetAnswers(budgetBody))
	stdout, stderr, err := executeCommand("report", "budget", "--csv")
	if err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	header := strings.SplitN(stdout, "\n", 2)[0]
	if header != strings.Join(budgetCSVFields, ",") {
		t.Errorf("csv header = %q, want %q", header, strings.Join(budgetCSVFields, ","))
	}
	if !strings.Contains(stdout, "Generic,fit,scale,570,") || strings.Contains(stdout, "own_data_share") {
		t.Errorf("csv rows:\n%s", stdout)
	}
}

// A goal of conversions shows what a conversion costs, and a source with no curve to read shows no next cost.
func TestReportBudgetTableInConversions(t *testing.T) {
	body := strings.Replace(budgetBody, `"goal":"revenue"`, `"goal":"conversions"`, 1)
	body = strings.Replace(body, `"note":null,"spend":15960`, `"note":"spend_barely_moved","spend":15960`, 1)
	body = strings.Replace(body, `"advice":"move"`, `"advice":"adjust"`, 1)
	budgetServer(t, true, budgetAnswers(body))
	stdout, stderr, err := executeCommand("report", "budget", "--table")
	if err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	for _, want := range []string{"Each conversion so far cost", "Next conversion costs", "$0.27", "$1.67", "Spend barely moved"} {
		if !strings.Contains(stdout, want) {
			t.Errorf("table lacks %q:\n%s", want, stdout)
		}
	}
	// Generic's next conversion (1/2.6 = $0.38) is not shown: its spend barely moved.
	if strings.Contains(stdout, "$0.38") || strings.Contains(stdout, "Next step") {
		t.Errorf("no next cost for a flat source, and no move column outside a move:\n%s", stdout)
	}
}

func TestBudgetMoney(t *testing.T) {
	for _, c := range []struct {
		f        float64
		currency string
		want     string
	}{
		{1234.5, "USD", "$1,234.50"},
		{0.004, "", "$0.00"},
		{-1234567.891, "USD", "-$1,234,567.89"},
		{999.999, "USD", "$1,000.00"},
		{1234.5, "EUR", "1,234.50 EUR"},
	} {
		if got := budgetMoney(c.f, c.currency); got != c.want {
			t.Errorf("budgetMoney(%v, %q) = %q, want %q", c.f, c.currency, got, c.want)
		}
	}
}
