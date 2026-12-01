package cmd

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync"
	"testing"
	"time"
)

// autopilotServer is an account in New York with two traffic source accounts
// over 2026-11-02..2026-11-29: #1 sells (5% of 100 clicks a day at $0.50, $30
// a sale) and #2 does not (0.5%). Account #1's clicks from "Elsewhere" sell
// nothing. Every request is checked against the window the command must ask.
type autopilotServer struct {
	t         *testing.T
	mu        sync.Mutex
	requests  []string
	convCode  int
	dropField string
}

func (s *autopilotServer) handler(w http.ResponseWriter, r *http.Request) {
	q := r.URL.Query()
	s.mu.Lock()
	s.requests = append(s.requests, r.URL.Path+"?"+q.Encode())
	s.mu.Unlock()
	path := r.URL.Path
	if q.Get("period") == "" && !strings.HasSuffix(path, "/conversions") &&
		(q.Get("time_from") != "2026-11-02" || q.Get("time_to") != "2026-11-29") {
		s.t.Errorf("%s asked for %s..%s, want 2026-11-02..2026-11-29 (the four weeks to yesterday in New York)", path, q.Get("time_from"), q.Get("time_to"))
	}
	row := func(id, name string, clicks, sales, revenue, cost float64) map[string]interface{} {
		m := map[string]interface{}{"id": id, "name": name, "total_clicks": clicks, "total_leads": sales, "total_income": revenue, "total_cost": cost}
		delete(m, s.dropField)
		return m
	}
	write := func(v interface{}) {
		b, err := json.Marshal(v)
		if err != nil {
			s.t.Fatal(err)
		}
		_, _ = w.Write(b)
	}
	cr := map[string]float64{"1": 0.05, "2": 0.005}
	bots := q.Get("show") == "filtered_bot"
	switch {
	case strings.HasSuffix(path, "/reports/timeseries") && q.Get("period") == "yesterday":
		write(map[string]interface{}{"data": []interface{}{}, "timezone": "America/New_York"})
	case strings.HasSuffix(path, "/reports/timeseries"):
		id := q.Get("ppc_account_id")
		var rows []interface{}
		start := time.Date(2026, 11, 2, 0, 0, 0, 0, time.UTC)
		for d := 0; d < 28; d++ {
			day := row("", "", 100, 100*cr[id], 100*cr[id]*30, 50)
			if bots {
				day = row("", "", 2, 0, 0, 1)
			}
			delete(day, "id")
			delete(day, "name")
			day["period"] = start.AddDate(0, 0, d).Format("2006-01-02")
			rows = append(rows, day)
		}
		write(map[string]interface{}{"data": rows, "timezone": "America/New_York", "truncated": false,
			"spend_ledger": map[string]interface{}{"note": "the ledger's cost reaches 2026-11-29"}})
	case strings.HasSuffix(path, "/reports/breakdown") && q.Get("breakdown") == "ppc_account":
		write(map[string]interface{}{"data": []interface{}{
			row("1", "Search A", 2800, 140, 4200, 1400), row("2", "Social B", 2800, 14, 420, 1400), row("0", "", 50, 0, 0, 0)}, "truncated": false})
	case strings.HasSuffix(path, "/reports/breakdown") && q.Get("breakdown") == "country" && q.Get("ppc_account_id") == "1":
		if bots {
			write(map[string]interface{}{"data": []interface{}{row("2", "Elsewhere", 56, 0, 0, 28)}, "truncated": false})
			return
		}
		write(map[string]interface{}{"data": []interface{}{
			row("1", "United States", 1960, 140, 4200, 980), row("2", "Elsewhere", 840, 0, 0, 420)}, "truncated": false})
	case strings.HasSuffix(path, "/reports/breakdown"):
		write(map[string]interface{}{"data": []interface{}{}, "truncated": false})
	case strings.HasSuffix(path, "/reports/daypart"), strings.HasSuffix(path, "/reports/weekpart"):
		write(map[string]interface{}{"data": []interface{}{}})
	case strings.HasSuffix(path, "/conversions"):
		if s.convCode != 0 {
			w.WriteHeader(s.convCode)
			_, _ = w.Write([]byte(`{"error":true,"message":"This key cannot read conversions"}`))
			return
		}
		// Sales a day after their clicks, newest first.
		end := time.Date(2026, 11, 30, 0, 0, 0, 0, mustZone(s.t, "America/New_York")).Unix() - 1
		var rows []interface{}
		for k := 1; k < 28; k++ {
			click := end - int64(k)*86400 - 3600
			rows = append(rows, map[string]interface{}{"conv_id": k, "click_time": click, "conv_time": click + 86400 + 60, "reverses_conv_id": nil, "superseded_by": nil})
		}
		write(map[string]interface{}{"data": rows, "pagination": map[string]interface{}{"total": len(rows), "limit": 500, "offset": 0}})
	default:
		s.t.Errorf("unexpected request %s", r.URL)
		w.WriteHeader(http.StatusNotFound)
	}
}

func mustZone(t *testing.T, name string) *time.Location {
	loc, err := time.LoadLocation(name)
	if err != nil {
		t.Fatal(err)
	}
	return loc
}

func startAutopilot(t *testing.T, s *autopilotServer) {
	t.Helper()
	srv := httptest.NewServer(withCapabilities(s.handler))
	t.Cleanup(srv.Close)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	old := reportNow
	// 22:00 on the 30th in New York: the 30th is not over, so the window ends on the 29th.
	reportNow = func() time.Time { return time.Date(2026, 12, 1, 3, 0, 0, 0, time.UTC) }
	t.Cleanup(func() { reportNow = old })
}

type autopilotAnswer struct {
	Data []struct {
		Source       string  `json:"source_id"`
		Kind         string  `json:"kind"`
		Where        string  `json:"where"`
		Dimension    string  `json:"dimension"`
		Segment      string  `json:"segment"`
		From         float64 `json:"from"`
		To           float64 `json:"to"`
		ChanceOfGain float64 `json:"chance_of_gain"`
		Evidence     struct {
			Clicks   float64 `json:"clicks"`
			Sales    float64 `json:"sales"`
			BotShare float64 `json:"bot_share"`
		} `json:"evidence"`
	} `json:"data"`
	Learned struct {
		SameDay float64 `json:"same_day_sale_share"`
	} `json:"learned"`
	Window map[string]interface{} `json:"window"`
	Notes  []string               `json:"notes"`
	Seed   string                 `json:"seed"`
}

// TestAutopilotSuggestPlansEveryTrafficSourceAccount runs `autopilot suggest` and its MCP tool on one
// install: the window is the account's four whole weeks, the seller is raised at most 2x, the account that
// does not sell is paused or cut, the segment that only costs is excluded with its evidence, and the same
// data gives the same answer, from the command and from the tool.
func TestAutopilotSuggestPlansEveryTrafficSourceAccount(t *testing.T) {
	s := &autopilotServer{t: t}
	startAutopilot(t, s)

	out, stderr, err := executeCommand("autopilot", "suggest", "--dims", "country", "--json")
	if err != nil {
		t.Fatalf("autopilot suggest: %v\n%s", err, stderr)
	}
	var a autopilotAnswer
	if err := json.Unmarshal([]byte(out), &a); err != nil {
		t.Fatalf("not JSON: %v\n%s", err, out)
	}
	if a.Window["time_from"] != "2026-11-02" || a.Window["time_to"] != "2026-11-29" || a.Window["timezone"] != "America/New_York" {
		t.Errorf("window %v", a.Window)
	}
	if a.Seed != "2026-11-02..2026-11-29" {
		t.Errorf("seed %q, want the window", a.Seed)
	}
	kinds := map[string]bool{}
	for _, m := range a.Data {
		kinds[m.Source+":"+m.Kind] = true
		switch {
		case m.Source == "1" && m.Kind == "raise":
			if m.From != 350 || m.To > 700 || m.To <= 350 || m.Where != "ad_platform" {
				t.Errorf("raise %+v: want from last week's $350 to at most $700 a week, on the ad platform", m)
			}
		case m.Source == "1" && m.Kind == "block":
			if m.Dimension != "country" || m.Segment != "Elsewhere" || m.Evidence.Clicks != 840 || m.Evidence.BotShare != 0.067 || m.ChanceOfGain < 0.8 {
				t.Errorf("block %+v: want Elsewhere's 840 clicks, 56 of them bots", m)
			}
		}
	}
	if !kinds["1:raise"] || !kinds["1:block"] || (!kinds["2:pause"] && !kinds["2:cut"]) {
		t.Errorf("moves %v: want #1 raised and Elsewhere blocked, #2 paused or cut", kinds)
	}
	for _, m := range a.Data {
		if m.Source == "0" {
			t.Errorf("the clicks with no traffic source account were planned: %+v", m)
		}
	}
	// Every sale in the ledger came a day after its click; a development factor is held to 3 at most,
	// so the click day keeps a third of day 1, against the prior's 0.6.
	if a.Learned.SameDay > 0.35 {
		t.Errorf("same-day share %v: every sale in the ledger came a day after its click", a.Learned.SameDay)
	}
	if len(a.Notes) == 0 || !strings.Contains(a.Notes[0], "27 sales") {
		t.Errorf("notes %q: the first should say the lag came from the ledger's 27 sales", a.Notes)
	}
	for _, r := range s.requests {
		if strings.Contains(r, "/conversions") && (!strings.Contains(r, "time_from=2026-11-02") || !strings.Contains(r, "limit=500")) {
			t.Errorf("conversions read as %s", r)
		}
	}

	again, _, err := executeCommand("autopilot", "suggest", "--dims", "country", "--json")
	if err != nil || again != out {
		t.Errorf("a second run differs (%v):\n%s\n%s", err, out, again)
	}
	for i, hosted := range []bool{false, true} {
		withHostedRun(t, hosted)
		mcpOut, mcpErr, err := mcpExecute(t, "mcp", "call", "autopilot_suggest", "--input", `{"dims":"country"}`)
		if err != nil {
			t.Fatalf("run %d: mcp call: %v\n%s", i, err, mcpErr)
		}
		var b autopilotAnswer
		if err := json.Unmarshal([]byte(mcpOut), &b); err != nil {
			t.Fatalf("run %d: the tool's answer is not JSON: %v\n%s", i, err, mcpOut)
		}
		x, _ := json.Marshal(a.Data)
		y, _ := json.Marshal(b.Data)
		if string(x) != string(y) {
			t.Errorf("run %d: the tool's moves differ from the command's:\n%s\n%s", i, x, y)
		}
	}
}

// The table is what a person reads: every move with its chance and evidence, and the notes on stderr.
func TestAutopilotSuggestTableSaysNothingChanged(t *testing.T) {
	startAutopilot(t, &autopilotServer{t: t})
	out, stderr, err := executeCommand("autopilot", "suggest", "--dims", "country", "--table")
	if err != nil {
		t.Fatalf("autopilot suggest: %v\n%s", err, stderr)
	}
	for _, want := range []string{"2026-11-02 to 2026-11-29 (America/New_York)", "Nothing was changed.", "Search A (#1), raise $350 →",
		"country: Elsewhere", "Evidence: 840 clicks, 0 sales", "Chance of gain"} {
		if !strings.Contains(out, want) {
			t.Errorf("the table has no %q:\n%s", want, out)
		}
	}
	if !strings.Contains(stderr, "Note: How late sales come is learned from 27 sales") {
		t.Errorf("stderr %q", stderr)
	}
}

// A key without the conversions scope still gets suggestions, from the generic sale lag, and is told so.
func TestAutopilotSuggestWithoutConversionsUsesThePrior(t *testing.T) {
	startAutopilot(t, &autopilotServer{t: t, convCode: http.StatusForbidden})
	out, stderr, err := executeCommand("autopilot", "suggest", "--dims", "none", "--json")
	if err != nil {
		t.Fatalf("autopilot suggest: %v\n%s", err, stderr)
	}
	var a autopilotAnswer
	if err := json.Unmarshal([]byte(out), &a); err != nil {
		t.Fatal(err)
	}
	if len(a.Notes) == 0 || !strings.Contains(a.Notes[0], "generic prior") || a.Learned.SameDay != 0.6 {
		t.Errorf("notes %q, same-day %v: want the prior, said", a.Notes, a.Learned.SameDay)
	}
}

// A figure the server did not send is its error, never a zero that would read as no cost or no sales.
func TestAutopilotSuggestRefusesAMissingFigure(t *testing.T) {
	startAutopilot(t, &autopilotServer{t: t, dropField: "total_cost"})
	_, _, err := executeCommand("autopilot", "suggest", "--dims", "none", "--json")
	if err == nil || exitCodeForError(err) != ExitServer || !strings.Contains(err.Error(), "total_cost is missing") {
		t.Fatalf("err %v (exit %d), want a server error naming total_cost", err, exitCodeForError(err))
	}
}

func TestAutopilotSuggestRefusesBadFlags(t *testing.T) {
	startAutopilot(t, &autopilotServer{t: t})
	for _, c := range []struct {
		args []string
		want string
	}{
		{[]string{"--weeks", "1"}, "--weeks must be a whole number from 2 to 12"},
		{[]string{"--weeks", "13"}, "--weeks must be"},
		{[]string{"--dims", "country,planet"}, `--dims: "planet" is not a dimension`},
		{[]string{"--dims", "country,region,device_type,browser,platform,isp,keyword"}, "at most 6"},
		{[]string{"--weekly-budget", "-5"}, "--weekly-budget must be a positive amount"},
		{[]string{"--step", "abc"}, "--step must be a positive amount"},
		{[]string{"--payout", "NaN"}, "--payout must be a positive amount"},
		{[]string{"--end", "2026-13-01"}, "--end must be a date"},
		{[]string{"--end", "2026-11-30"}, "is not a whole day yet"},
		{[]string{"--ppc-network-id", "none"}, "--ppc-network-id must be a positive whole-number id"},
		{[]string{"--max-sources", "16"}, "--max-sources must be"},
	} {
		_, _, err := executeCommand(append([]string{"autopilot", "suggest", "--json"}, c.args...)...)
		if err == nil || !strings.Contains(err.Error(), c.want) {
			t.Errorf("%v: err %v, want %q", c.args, err, c.want)
			continue
		}
		if exitCodeForError(err) != ExitValidation || hintFor(err) == "" {
			t.Errorf("%v: exit %d, hint %q: want a validation error with a next step", c.args, exitCodeForError(err), hintFor(err))
		}
	}
}

// --end is a day in the account's zone, and the window ends at its last second there.
func TestAutopilotSuggestEndsTheWindowOnTheDayAsked(t *testing.T) {
	s := &autopilotServer{t: t}
	startAutopilot(t, s)
	_, stderr, err := executeCommand("autopilot", "suggest", "--dims", "none", "--end", "2026-11-29", "--seed", "x", "--json")
	if err != nil {
		t.Fatalf("%v\n%s", err, stderr)
	}
	// The handler holds every request to 2026-11-02..2026-11-29.
	if len(s.requests) < 4 {
		t.Fatalf("requests %v", s.requests)
	}
}
