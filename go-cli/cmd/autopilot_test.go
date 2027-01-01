package cmd

import (
	"encoding/json"
	"fmt"
	"math"
	"net/http"
	"net/http/httptest"
	"strconv"
	"strings"
	"sync"
	"testing"
	"time"

	"p202/internal/api"
	"p202/internal/autopilot"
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
	// convMode: "midnight" sells an hour after each click, across midnight;
	// "paged" says more sales remain than the page holds; "unpaid" adds
	// rows the reports do not count as sales.
	convMode      string
	truncated     bool // the daily timeseries says it was cut short
	extraAccounts bool // an account with cost and no clicks
	manyCountries bool // 40 countries, more than the rows and bot rows read
	// otherCurrency says where account otherID's rows earned in euros too: "window" in all of them, "day" in
	// one day, "segment" in one country, "refunded" in all, with nothing left of it.
	otherCurrency, otherID string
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
		m := map[string]interface{}{"id": id, "name": name, "total_clicks": clicks, "total_leads": sales, "total_income": revenue, "total_cost": cost, "total_net": revenue - cost}
		delete(m, s.dropField)
		return m
	}
	// euros marks a row as the server answers one that earned in another currency.
	euros := func(m map[string]interface{}, amount float64) map[string]interface{} {
		m["other_currencies"] = []interface{}{map[string]interface{}{"currency": "EUR", "conversions": 10, "amount": amount}}
		if amount != 0 {
			m["total_net"] = nil
		}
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
			if id == s.otherID && !bots && (s.otherCurrency == "window" || (s.otherCurrency == "day" && d == 3)) {
				day = euros(day, 900)
			}
			delete(day, "id")
			delete(day, "name")
			day["period"] = start.AddDate(0, 0, d).Format("2006-01-02")
			rows = append(rows, day)
		}
		write(map[string]interface{}{"data": rows, "timezone": "America/New_York", "truncated": s.truncated,
			"spend_ledger": map[string]interface{}{"note": "the ledger's cost reaches 2026-11-29"}})
	case strings.HasSuffix(path, "/reports/breakdown") && q.Get("breakdown") == "ppc_account":
		rows := []interface{}{row("1", "Search A", 2800, 140, 4200, 1400), row("2", "Social B", 2800, 14, 420, 1400), row("0", "", 50, 0, 0, 0)}
		for _, v := range rows {
			if m := v.(map[string]interface{}); m["id"] == s.otherID {
				switch s.otherCurrency {
				case "window":
					euros(m, 900)
				case "refunded":
					euros(m, 0)
				}
			}
		}
		if s.extraAccounts {
			rows = append(rows, row("3", "Idle C", 0, 0, 0, 25))
		}
		write(map[string]interface{}{"data": rows, "truncated": false})
	case strings.HasSuffix(path, "/reports/breakdown") && q.Get("breakdown") == "country" && q.Get("ppc_account_id") == "1" && s.manyCountries:
		// Countries 1..40, the most clicks first; bot clicks rise with the id, so
		// the bot rows read (the most bots first) leave out countries 1..10.
		var rows []interface{}
		for k := 1; k <= 40; k++ {
			if bots {
				rows = append(rows, row(strconv.Itoa(41-k), "C"+strconv.Itoa(41-k), float64(41-k)/10, 0, 0, 0))
			} else {
				rows = append(rows, row(strconv.Itoa(k), "C"+strconv.Itoa(k), 70, 3.5, 105, 35))
			}
		}
		write(map[string]interface{}{"data": rows, "truncated": false})
	case strings.HasSuffix(path, "/reports/breakdown") && q.Get("breakdown") == "country" && q.Get("ppc_account_id") == "1":
		if bots {
			write(map[string]interface{}{"data": []interface{}{row("2", "Elsewhere", 56, 0, 0, 28)}, "truncated": false})
			return
		}
		us := row("1", "United States", 1960, 140, 4200, 980)
		if s.otherCurrency == "segment" {
			us = euros(us, 900)
		}
		write(map[string]interface{}{"data": []interface{}{
			us, row("2", "Elsewhere", 840, 0, 0, 420)}, "truncated": false})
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
			conv := click + 86400 + 60
			if s.convMode == "midnight" {
				click = end - int64(k)*86400 - 1799 // 23:30
				conv = click + 3600                 // 00:30 the next day
			}
			rows = append(rows, map[string]interface{}{"conv_id": k, "click_time": click, "conv_time": conv, "reverses_conv_id": nil, "superseded_by": nil, "payable": true})
			if s.convMode == "unpaid" {
				rows = append(rows,
					map[string]interface{}{"conv_id": 100 + k, "click_time": click, "conv_time": click + 60, "payable": false},
					map[string]interface{}{"conv_id": 200 + k, "click_time": click, "conv_time": click + 60, "superseded_reason": "replaced_by_postback"},
					map[string]interface{}{"conv_id": 300 + k, "click_time": click, "conv_time": click + 60, "reverses_conv_id": k})
			}
		}
		total := len(rows)
		if s.convMode == "paged" {
			total = 1000
		}
		write(map[string]interface{}{"data": rows, "pagination": map[string]interface{}{"total": total, "limit": 500, "offset": 0}})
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
	Window      map[string]interface{}   `json:"window"`
	NotModelled []map[string]interface{} `json:"not_modelled"`
	Notes       []string                 `json:"notes"`
	Seed        string                   `json:"seed"`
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
	if len(a.Notes) == 0 || !strings.Contains(a.Notes[0], "27 payable sales") {
		t.Errorf("notes %q: the first should say the lag came from the ledger's 27 payable sales", a.Notes)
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
	if !strings.Contains(stderr, "Note: How late sales come is learned from 27 payable sales") {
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

// A timeseries the server cut short is missing its latest days, never a source that stopped.
func TestAutopilotSuggestRefusesATruncatedTimeseries(t *testing.T) {
	startAutopilot(t, &autopilotServer{t: t, truncated: true})
	_, _, err := executeCommand("autopilot", "suggest", "--dims", "none", "--json")
	if err == nil || exitCodeForError(err) != ExitServer || !strings.Contains(err.Error(), "cut the daily timeseries") || !strings.Contains(hintFor(err), "--weeks") {
		t.Fatalf("err %v (exit %d, hint %q), want a server error saying the series was cut, with --weeks as the next step", err, exitCodeForError(err), hintFor(err))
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
		{[]string{"--weekly-budget", "50"}, "--weekly-budget must be at least 100"},
		{[]string{"--step", "abc"}, "--step must be a positive amount"},
		{[]string{"--step", "400"}, "--step must be at most 100"},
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

// Sales are aged by the account's calendar days: a sale an hour after a click
// at 23:30 came the next day, not the same one.
func TestAutopilotSuggestCountsLateSalesByCalendarDay(t *testing.T) {
	startAutopilot(t, &autopilotServer{t: t, convMode: "midnight"})
	out, stderr, err := executeCommand("autopilot", "suggest", "--dims", "none", "--json")
	if err != nil {
		t.Fatalf("%v\n%s", err, stderr)
	}
	var a autopilotAnswer
	if err := json.Unmarshal([]byte(out), &a); err != nil {
		t.Fatal(err)
	}
	if a.Learned.SameDay > 0.35 {
		t.Errorf("same-day share %v: every sale came the day after its click's day", a.Learned.SameDay)
	}
}

// Only the payable sales the reports count teach the lag: a reversal, a superseded row and a row that
// pays nothing are left out.
func TestAutopilotSuggestLearnsTheLagFromPayableSalesOnly(t *testing.T) {
	startAutopilot(t, &autopilotServer{t: t, convMode: "unpaid"})
	out, stderr, err := executeCommand("autopilot", "suggest", "--dims", "none", "--json")
	if err != nil {
		t.Fatalf("%v\n%s", err, stderr)
	}
	var a autopilotAnswer
	if err := json.Unmarshal([]byte(out), &a); err != nil {
		t.Fatal(err)
	}
	if len(a.Notes) == 0 || !strings.Contains(a.Notes[0], "from 27 payable sales") || a.Learned.SameDay > 0.35 {
		t.Errorf("notes %q, same-day %v: want the 27 payable sales, each a day after its click", a.Notes, a.Learned.SameDay)
	}
}

// When more sales remain than one page holds, only the click days after the oldest sale read are whole,
// so the clicks before it do not teach the lag.
func TestAutopilotSuggestLearnsOnlyFromClickDaysThePageCovers(t *testing.T) {
	startAutopilot(t, &autopilotServer{t: t, convMode: "paged"})
	out, stderr, err := executeCommand("autopilot", "suggest", "--dims", "none", "--json")
	if err != nil {
		t.Fatalf("%v\n%s", err, stderr)
	}
	var a autopilotAnswer
	if err := json.Unmarshal([]byte(out), &a); err != nil {
		t.Fatal(err)
	}
	// The oldest sale read came on the 3rd; clicks from the 4th on are whole: 25 of the 27.
	if len(a.Notes) == 0 || !strings.Contains(a.Notes[0], "from 25 payable sales") {
		t.Errorf("notes %q: want the 25 sales of the click days the page covers", a.Notes)
	}
}

// Every account the plan leaves out is listed with why: clicks with no account, an account with cost and
// no clicks, and the accounts past --max-sources.
func TestAutopilotSuggestSaysWhatItDidNotPlanAndWhy(t *testing.T) {
	startAutopilot(t, &autopilotServer{t: t, extraAccounts: true})
	out, stderr, err := executeCommand("autopilot", "suggest", "--dims", "none", "--max-sources", "1", "--json")
	if err != nil {
		t.Fatalf("%v\n%s", err, stderr)
	}
	var a autopilotAnswer
	if err := json.Unmarshal([]byte(out), &a); err != nil {
		t.Fatal(err)
	}
	why := map[string]string{}
	for _, n := range a.NotModelled {
		w, _ := n["why"].(string)
		why[fmt.Sprint(n["source_id"])] = w
	}
	for id, want := range map[string]string{"<nil>": "name no traffic source account", "3": "cost but no clicks", "2": "past --max-sources"} {
		if !strings.Contains(why[id], want) {
			t.Errorf("not_modelled %v: want %s listed with %q", a.NotModelled, id, want)
		}
	}
	if len(a.NotModelled) != 3 {
		t.Errorf("not_modelled %v: want three entries", a.NotModelled)
	}
	table, _, err := executeCommand("autopilot", "suggest", "--dims", "none", "--max-sources", "1", "--table")
	if err != nil || !strings.Contains(table, "Not planned: (no traffic source account), $0, 50 clicks") || !strings.Contains(table, "Not planned: Idle C (#3), $25, 0 clicks") {
		t.Errorf("table (%v):\n%s", err, table)
	}
}

// A row past the bot rows read gets the source's bot share of its clicks, at most the fewest bot clicks
// read, and the notes say so: never none.
func TestAutopilotSuggestEstimatesBotsPastTheRowsRead(t *testing.T) {
	startAutopilot(t, &autopilotServer{t: t, manyCountries: true})
	out, stderr, err := executeCommand("autopilot", "suggest", "--dims", "country", "--json")
	if err != nil {
		t.Fatalf("%v\n%s", err, stderr)
	}
	var a autopilotAnswer
	if err := json.Unmarshal([]byte(out), &a); err != nil {
		t.Fatal(err)
	}
	found := false
	for _, n := range a.Notes {
		found = found || strings.HasPrefix(n, "country: some rows were past the bot clicks read")
	}
	if !found {
		t.Errorf("notes %q: want the estimate said", a.Notes)
	}
	// The bot rows read are countries 40..11, the fewest 1.1 bot clicks; countries 1..10 were not among them.
	c, err := api.NewFromConfig()
	if err != nil {
		t.Fatal(err)
	}
	r := &autopilotReader{c: c, window: map[string]string{"time_from": "2026-11-02", "time_to": "2026-11-29"}}
	read, _, err := r.segments("1", "country", autopilotSegmentRows)
	if err != nil {
		t.Fatal(err)
	}
	if len(read) != autopilotSegmentRows || !read[0].botsOver || read[0].botsCeil != 1.1 || read[10].botsOver || read[10].bots != 1.1 {
		t.Fatalf("rows %+v: want countries 1..10 past the bot rows read, at most 1.1 bots, and 11's 1.1 read", read)
	}
	estimateBots(read, autopilot.Row{Clicks: 2800, Bots: 56})
	if read[0].bots != 1.1 {
		t.Errorf("country 1 has %v bots, want the 2%% share of its 70 clicks held to the 1.1 the bot rows allow", read[0].bots)
	}
	rows := []segRow{{clicks: 70, botsOver: true, botsCeil: 11}, {clicks: 70, botsOver: true, botsCeil: 1}, {clicks: 70, bots: 5}}
	if !estimateBots(rows, autopilot.Row{Clicks: 2800, Bots: 56}) {
		t.Fatal("no row was estimated")
	}
	if math.Abs(rows[0].bots-1.4) > 1e-9 || rows[1].bots != 1 || rows[2].bots != 5 {
		t.Errorf("bots %v, %v, %v: want 2%% of 70, held to 1, and the read row's 5", rows[0].bots, rows[1].bots, rows[2].bots)
	}
}

// An account with revenue in another currency has no profit to plan on: its euros are not in total_income, so it
// would read as a loss. It gets no move and is named with why, and the account beside it is planned as before.
func TestAutopilotSuggestPlansNoMoveOnRevenueInTwoCurrencies(t *testing.T) {
	run := func(t *testing.T, s *autopilotServer, args ...string) (map[string]bool, autopilotAnswer, float64) {
		t.Helper()
		s.t = t
		startAutopilot(t, s)
		out, stderr, err := executeCommand(append([]string{"autopilot", "suggest", "--dims", "country", "--json"}, args...)...)
		if err != nil {
			t.Fatalf("%v\n%s", err, stderr)
		}
		var a autopilotAnswer
		var pool struct {
			Weekly float64 `json:"weekly_pool"`
		}
		if err := json.Unmarshal([]byte(out), &a); err != nil {
			t.Fatal(err)
		}
		if err := json.Unmarshal([]byte(out), &pool); err != nil {
			t.Fatal(err)
		}
		kinds := map[string]bool{}
		for _, m := range a.Data {
			kinds[m.Source+":"+m.Kind] = true
		}
		return kinds, a, pool.Weekly
	}
	unknown := func(a autopilotAnswer, id string) bool {
		for _, n := range a.NotModelled {
			if why, _ := n["why"].(string); n["source_id"] == id && strings.Contains(why, "another currency") {
				return true
			}
		}
		return false
	}
	planned := func(kinds map[string]bool, id string) bool {
		for k := range kinds {
			if strings.HasPrefix(k, id+":") {
				return true
			}
		}
		return false
	}

	for _, c := range []struct{ where, id, neighbour string }{{"window", "2", "1"}, {"day", "2", "1"}, {"segment", "1", "2"}} {
		t.Run(c.where, func(t *testing.T) {
			kinds, a, pool := run(t, &autopilotServer{otherCurrency: c.where, otherID: c.id})
			if planned(kinds, c.id) || !unknown(a, c.id) {
				t.Errorf("moves %v, not_modelled %v: want no move for #%s and its currency named", kinds, a.NotModelled, c.id)
			}
			if !planned(kinds, c.neighbour) || unknown(a, c.neighbour) || pool != 350 {
				t.Errorf("moves %v, pool %v: want #%s planned on its own $350", kinds, pool, c.neighbour)
			}
		})
	}
	t.Run("nothing left in the other currency", func(t *testing.T) {
		kinds, a, _ := run(t, &autopilotServer{otherCurrency: "refunded", otherID: "2"})
		if (!kinds["2:pause"] && !kinds["2:cut"]) || unknown(a, "2") {
			t.Errorf("moves %v, not_modelled %v: want #2 judged on the one currency it earned in", kinds, a.NotModelled)
		}
	})
	t.Run("a stated value per sale", func(t *testing.T) {
		kinds, a, _ := run(t, &autopilotServer{otherCurrency: "window", otherID: "2"}, "--payout", "30")
		if (!kinds["2:pause"] && !kinds["2:cut"]) || unknown(a, "2") {
			t.Errorf("moves %v, not_modelled %v: want #2 planned at $30 a sale", kinds, a.NotModelled)
		}
		if notes := strings.Join(a.Notes, "\n"); !strings.Contains(notes, "Social B (#2): part of the revenue is in another currency") {
			t.Errorf("notes %q: want #2's evidence revenue explained", notes)
		}
	})
	t.Run("it takes no place of --max-sources", func(t *testing.T) {
		kinds, a, _ := run(t, &autopilotServer{otherCurrency: "window", otherID: "1"}, "--max-sources", "1")
		if planned(kinds, "1") || !unknown(a, "1") || len(a.NotModelled) != 2 {
			t.Errorf("moves %v, not_modelled %v: want #1 left out and #2 read in its place", kinds, a.NotModelled)
		}
	})
}
