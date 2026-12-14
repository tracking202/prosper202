package cmd

import (
	"net/http"
	"net/http/httptest"
	"os"
	"strings"
	"sync"
	"testing"
)

// pacingAnswerJSON is GET /reports/pacing's answer as the server writes it (testdata/pacing_answer.json,
// Pacing::answer() on PacingTest's days for the target that binds, Meta's rules, budget 60000, target 27).
func pacingAnswerJSON(t *testing.T) string {
	t.Helper()
	b, err := os.ReadFile("testdata/pacing_answer.json")
	if err != nil {
		t.Fatal(err)
	}
	return string(b)
}

type pacingFake struct {
	mu       sync.Mutex
	requests []string
	status   int
	body     string
	feature  bool
}

func (f *pacingFake) start(t *testing.T) {
	t.Helper()
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		f.mu.Lock()
		f.requests = append(f.requests, r.URL.Path+"?"+r.URL.RawQuery)
		f.mu.Unlock()
		switch {
		case strings.HasSuffix(r.URL.Path, "/capabilities"):
			if f.feature {
				_, _ = w.Write([]byte(`{"data":{"features":{"report_pacing":true}}}`))
			} else {
				_, _ = w.Write([]byte(`{"data":{"features":{}}}`))
			}
		case strings.HasSuffix(r.URL.Path, "/versions"):
			_, _ = w.Write([]byte(`{"data":{"current":"v3","supported":["v3"]}}`))
		case strings.HasSuffix(r.URL.Path, "/reports/pacing"):
			if f.status != 0 {
				w.WriteHeader(f.status)
			}
			_, _ = w.Write([]byte(f.body))
		default:
			t.Errorf("unexpected request %s", r.URL)
			w.WriteHeader(http.StatusNotFound)
		}
	}))
	t.Cleanup(srv.Close)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
}

func (f *pacingFake) asked() []string {
	f.mu.Lock()
	defer f.mu.Unlock()
	var out []string
	for _, r := range f.requests {
		if strings.Contains(r, "/reports/pacing") {
			out = append(out, r)
		}
	}
	return out
}

// The flags reach the server under its names, written either way, and nothing unasked is sent.
func TestPacingSendsWhatWasAsked(t *testing.T) {
	for _, args := range [][]string{
		{"report", "pacing", "--budget", "45000", "--target-cpa", "27.5", "--daily-budget", "1500", "--platform", "google", "--ppc-network-id", "3", "--json"},
		{"report", "pacing", "--budget=45000", "--target-cpa=27.5", "--daily-budget=1500", "--platform=google", "--ppc-network-id=3", "--json"},
	} {
		fake := &pacingFake{body: pacingAnswerJSON(t), feature: true}
		fake.start(t)
		if _, stderr, err := executeCommand(args...); err != nil {
			t.Fatalf("%v: %v\n%s", args, err, stderr)
		}
		got := fake.asked()
		if len(got) != 1 {
			t.Fatalf("asked %v, want one GET /reports/pacing", got)
		}
		for _, want := range []string{"budget=45000", "target_cpa=27.5", "daily_budget=1500", "platform=google", "ppc_network_id=3"} {
			if !strings.Contains(got[0], want) {
				t.Errorf("%s does not carry %s", got[0], want)
			}
		}
	}
	fake := &pacingFake{body: pacingAnswerJSON(t), feature: true}
	fake.start(t)
	stdout, stderr, err := executeCommand("report", "pacing", "--json")
	if err != nil {
		t.Fatalf("%v\n%s", err, stderr)
	}
	if got := fake.asked(); len(got) != 1 || !strings.HasSuffix(got[0], "/reports/pacing?") {
		t.Errorf("a bare call asked %v, want no parameters", got)
	}
	if !strings.Contains(stdout, `"daily_budget"`) || !strings.Contains(stdout, `"schedule"`) {
		t.Errorf("--json does not carry the server's answer: %.300s", stdout)
	}
}

// A figure the server would refuse is refused before asking, naming the flag and what it takes.
func TestPacingRefusesBadFlagsBeforeAsking(t *testing.T) {
	cases := []struct {
		args []string
		want string
	}{
		{[]string{"--budget", "45,000"}, "--budget \"45,000\""},
		{[]string{"--budget", "$45000"}, "no currency sign"},
		{[]string{"--budget", "0"}, "above zero"},
		{[]string{"--target-cpa", "-5"}, "--target-cpa"},
		{[]string{"--daily-budget", "1.005"}, "up to 2 decimals"},
		{[]string{"--budget", "1e5"}, "above zero"},
		{[]string{"--platform", "tiktok"}, "google"},
		{[]string{"--period", "thismonth"}, "period"},
		{[]string{"--schedule"}, "--schedule"},
	}
	for _, c := range cases {
		fake := &pacingFake{body: pacingAnswerJSON(t), feature: true}
		fake.start(t)
		_, _, err := executeCommand(append([]string{"report", "pacing", "--json"}, c.args...)...)
		if err == nil {
			t.Fatalf("%v was accepted", c.args)
		}
		if !strings.Contains(err.Error(), c.want) {
			t.Errorf("%v: %q does not say %q", c.args, err.Error(), c.want)
		}
		if code := exitCodeForError(err); code != ExitValidation {
			t.Errorf("%v: exit code %d, want %d (a validation error)", c.args, code, ExitValidation)
		}
		if got := fake.asked(); len(got) != 0 {
			t.Errorf("%v: asked %v before refusing", c.args, got)
		}
	}
	fake := &pacingFake{body: pacingAnswerJSON(t), feature: true}
	fake.start(t)
	_, _, err := executeCommand("report", "pacing", "--schedule")
	if hint := hintFor(err); !strings.Contains(hint, "--budget 45000 --schedule") {
		t.Errorf("--schedule alone hints %q", hint)
	}
}

// A server before the endpoint answers 404 and does not say features.report_pacing: the hint is to upgrade.
func TestPacingOnAServerWithoutItSaysUpgrade(t *testing.T) {
	fake := &pacingFake{status: http.StatusNotFound, body: `{"error":{"message":"Not found","code":404}}`}
	fake.start(t)
	_, _, err := executeCommand("report", "pacing", "--budget", "45000")
	if err == nil {
		t.Fatal("a 404 was not an error")
	}
	if hint := hintFor(err); !strings.Contains(hint, "features.report_pacing") || !strings.Contains(hint, "upgrade") {
		t.Errorf("hint %q does not say to upgrade", hint)
	}
}

// For people: the figures table, then the answer in words on stderr; --schedule lists the days left.
func TestPacingTablesAndWords(t *testing.T) {
	fake := &pacingFake{body: pacingAnswerJSON(t), feature: true}
	fake.start(t)
	stdout, stderr, err := executeCommand("report", "pacing", "--budget", "60000", "--target-cpa", "27", "--platform", "meta")
	if err != nil {
		t.Fatalf("%v\n%s", err, stderr)
	}
	for _, want := range []string{"Spend", "Conversions", "Cost per sale", "Budget", "Daily budget to set", "USD"} {
		if !strings.Contains(stdout, want) {
			t.Errorf("the table has no %q:\n%s", want, stdout)
		}
	}
	for _, want := range []string{
		"2026-12: 9 days read through yesterday, 22 days left with today, in America/New_York.",
		"under the 60000.00 USD budget",
		"Set the average daily budget to",
		"that keeps the month at the 27.00 USD cost per sale",
		"Meta can run a day over",
		"Hold at",
		"The next sale costs about",
	} {
		if !strings.Contains(stderr, want) {
			t.Errorf("stderr does not say %q:\n%s", want, stderr)
		}
	}

	fake = &pacingFake{body: pacingAnswerJSON(t), feature: true}
	fake.start(t)
	stdout, stderr, err = executeCommand("report", "pacing", "--budget", "60000", "--schedule", "--csv")
	if err != nil {
		t.Fatalf("%v\n%s", err, stderr)
	}
	lines := strings.Split(strings.TrimSpace(stdout), "\n")
	if len(lines) != 23 {
		t.Fatalf("--schedule --csv printed %d lines, want a header and the 22 days left:\n%s", len(lines), stdout)
	}
	if !strings.HasPrefix(lines[1], "2026-12-10,thu,") || !strings.HasPrefix(lines[22], "2026-12-31,thu,") {
		t.Errorf("the days run %q to %q", lines[1], lines[22])
	}
}

func TestPacingShowsObservedRevenueWithoutAForecast(t *testing.T) {
	fake := &pacingFake{feature: true, body: `{"data":{"currency":"USD","tracked":true,"so_far":{"revenue":-30},"forecast":{"revenue":null}}}`}
	fake.start(t)
	stdout, stderr, err := executeCommand("report", "pacing", "--csv")
	if err != nil {
		t.Fatalf("%v\n%s", err, stderr)
	}
	if !strings.Contains(stdout, "Revenue,-30.00 USD,-,") {
		t.Errorf("the revenue row should show the refund and no forecast:\n%s", stdout)
	}
}

// With no clicks in the window the table is empty and the server's note says why.
func TestPacingWithNothingTrackedSaysSo(t *testing.T) {
	fake := &pacingFake{feature: true, body: `{"data":{"month":{"month":"2026-12","start":"2026-12-01","end":"2026-12-31","days":31,"days_done":9,"days_left":22,"through":"2026-12-09"},` +
		`"budget":null,"target_cpa":null,"daily_budget":null,"platform":{"id":"none","label":"None","note":""},"tracked":false,` +
		`"notes":["No clicks in the last 63 days, so there is nothing to forecast from."],"today":"2026-12-10","timezone":"UTC","currency":"USD"},"other_currencies":[]}`}
	fake.start(t)
	_, stderr, err := executeCommand("report", "pacing")
	if err != nil {
		t.Fatalf("%v\n%s", err, stderr)
	}
	if !strings.Contains(stderr, "Note: No clicks in the last 63 days") {
		t.Errorf("stderr: %s", stderr)
	}
}

// A spent budget leaves the target nothing to limit, and the words say so.
func TestPacingSaysASpentBudgetLeavesTheTargetNothingToLimit(t *testing.T) {
	a, err := parsePacing([]byte(`{"data":{"currency":"USD","target_cpa":24.5,"target":{"state":"budget_spent","rough":true}}}`))
	if err != nil {
		t.Fatal(err)
	}
	got := strings.Join(a.targetLines(), "\n")
	if !strings.Contains(got, "The 24.50 USD target has nothing left to limit: the month's budget is already spent.") {
		t.Errorf("targetLines: %q", got)
	}
}

// Out of reach names the lowest the month can land and the spend that gets
// it there, and a month with no sale yet says so rather than a blank cost.
func TestPacingOutOfReachNamesTheLowestTheMonthCanLand(t *testing.T) {
	a, err := parsePacing([]byte(`{"data":{"currency":"USD","target_cpa":5,"so_far":{"spend":1900,"cpa":null},` +
		`"target":{"state":"out_of_reach","best_month_cpa":700.45,"best_daily_spend":300,"rough":false}}}`))
	if err != nil {
		t.Fatal(err)
	}
	got := strings.Join(a.targetLines(), "\n")
	if !strings.Contains(got, "The month can't get back to the 5.00 USD target (no sales yet this month on 1900.00 USD spent): the lowest it can land is near 700.45 USD per sale, at about 300.00 USD a day. No daily spend up to three times the recent pace gets it there.") {
		t.Errorf("targetLines: %q", got)
	}
	if strings.Contains(got, "30%") {
		t.Errorf("targetLines still name 30%% of the pace: %q", got)
	}
}

// A budget spent to the cent is not "0.00 over".
func TestPacingABudgetSpentExactlyIsNotOver(t *testing.T) {
	for body, over := range map[string]bool{
		`{"data":{"currency":"USD","budget":900,"so_far":{"spend":900},"plan":{"set_by":"budget_spent","remaining":0}}}`:   false,
		`{"data":{"currency":"USD","budget":900,"so_far":{"spend":950},"plan":{"set_by":"budget_spent","remaining":-50}}}`: true,
	} {
		a, err := parsePacing([]byte(body))
		if err != nil {
			t.Fatal(err)
		}
		got := strings.Join(a.planLines(), "\n")
		if strings.Contains(got, "USD over") != over || strings.Contains(got, " 0.00 USD over") {
			t.Errorf("planLines for %s: %q", body, got)
		}
	}
}

// The month so far counts the sales still to come and the unfinished days at their expected spend, and a
// first look with no budget names last month's spend as one to try.
func TestPacingCountsSalesStillToComeAndOffersLastMonth(t *testing.T) {
	a, err := parsePacing([]byte(`{"data":{"currency":"USD","tracked":true,"budget":null,"month":{"month":"2026-12","days_done":9,"days_left":22},` +
		`"last_month":{"month":"2026-11","spend":30531.36,"usable":true},` +
		`"so_far":{"spend":8000,"spend_expected":8264.52,"conversions":337,"conversions_to_come":10.8,"conversions_expected":347.8,"cpa":23.76},` +
		`"forecast":{"spend":{"low":1,"mid":2,"high":3},"conversions":{"low":1,"mid":2,"high":3},"cpa":24}}}`))
	if err != nil {
		t.Fatal(err)
	}
	rows := a.figureRows()
	if rows[0]["so_far"] != "8264.52 USD" || rows[1]["so_far"] != "348" {
		t.Errorf("so far: spend %v, conversions %v", rows[0]["so_far"], rows[1]["so_far"])
	}
	got := strings.Join(a.lines(false), "\n")
	for _, want := range []string{
		"Conversions so far: 337 in, about 11 still to come on this month's clicks.",
		"No --budget given. Last month (2026-11) spent 30531.36 USD: `--budget 30531.36` plans against that.",
	} {
		if !strings.Contains(got, want) {
			t.Errorf("lines do not say %q:\n%s", want, got)
		}
	}

	// A server from before these fields answers with what it has.
	old, err := parsePacing([]byte(`{"data":{"currency":"USD","tracked":true,"budget":60000,"so_far":{"spend":8000,"conversions":337}}}`))
	if err != nil {
		t.Fatal(err)
	}
	rows = old.figureRows()
	if rows[0]["so_far"] != "8000.00 USD" || rows[1]["so_far"] != "337" {
		t.Errorf("an older answer: spend %v, conversions %v", rows[0]["so_far"], rows[1]["so_far"])
	}
	if strings.Contains(strings.Join(old.lines(false), "\n"), "Last month") {
		t.Error("with a budget, last month is not offered")
	}
}
