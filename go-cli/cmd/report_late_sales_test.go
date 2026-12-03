package cmd

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync"
	"testing"
)

const lateSalesAnswerJSON = `{"data":{
 "days":[{"date":"2026-11-30","total_clicks":100,"total_cost":30,"sales_seen":3,"sales_to_come":1.5,"sales_expected":4.5,"sales_low":3,"sales_high":6,"cpa_seen":10,"cpa_expected":6.67,"roi_seen":20,"roi_expected":80},
         {"date":"2026-12-01","total_clicks":50,"total_cost":15,"sales_seen":0,"sales_to_come":2.2,"sales_expected":2.2,"sales_low":0,"sales_high":4,"cpa_seen":null,"cpa_expected":6.82,"roi_seen":-100,"roi_expected":40}],
 "sources":[{"ppc_network_id":3,"ppc_network_name":"Search","curve":{"basis":"blended","own_weight":0.5,"sales_measured":20,"median_days":1.3,"days_to_80":4,"days_to_90":7},"totals":{"sales_seen":2,"sales_to_come":3,"sales_expected":5}},
            {"ppc_network_id":null,"ppc_network_name":null,"curve":{"basis":"account","own_weight":0,"sales_measured":0,"median_days":1.1,"days_to_80":3,"days_to_90":6},"totals":{"sales_seen":1,"sales_to_come":0.7,"sales_expected":1.7}}],
 "totals":{"total_clicks":150,"sales_seen":3,"sales_to_come":3.7,"sales_expected":6.7,"sales_low":4,"sales_high":10},
 "curve":{"basis":"preset","sales_measured":0,"sales_after_horizon":0}},
 "as_of":1796212800,"window_days":2,"horizon_days":30,"history_days":90,"fallback_curve":"days","timezone":"UTC"}`

type lateSalesFake struct {
	mu       sync.Mutex
	requests []string
	status   int
	body     string
}

func (f *lateSalesFake) start(t *testing.T) {
	t.Helper()
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		f.mu.Lock()
		f.requests = append(f.requests, r.URL.Path+"?"+r.URL.RawQuery)
		f.mu.Unlock()
		switch {
		case strings.HasSuffix(r.URL.Path, "/capabilities"):
			_, _ = w.Write([]byte(`{"data":{"features":{"report_late_sales":true}}}`))
		case strings.HasSuffix(r.URL.Path, "/versions"):
			_, _ = w.Write([]byte(`{"data":{"current":"v3","supported":["v3"]}}`))
		case strings.HasSuffix(r.URL.Path, "/reports/late-sales"):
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

func (f *lateSalesFake) asked() []string {
	f.mu.Lock()
	defer f.mu.Unlock()
	var out []string
	for _, r := range f.requests {
		if strings.Contains(r, "/reports/late-sales") {
			out = append(out, r)
		}
	}
	return out
}

// TestLateSalesSendsWhatWasAskedAndNoWindow: the flags reach the server under
// its names, and nothing unasked is sent (the server's defaults are the
// defaults).
func TestLateSalesSendsWhatWasAskedAndNoWindow(t *testing.T) {
	for _, args := range [][]string{
		{"report", "late-sales", "--days", "7", "--horizon", "45", "--history", "120", "--fallback-curve", "trial", "--ppc-network-id", "3", "--json"},
		{"report", "late-sales", "--days=7", "--horizon=45", "--history=120", "--fallback-curve=trial", "--ppc-network-id=3", "--json"},
	} {
		fake := &lateSalesFake{body: lateSalesAnswerJSON}
		fake.start(t)
		if _, stderr, err := executeCommand(args...); err != nil {
			t.Fatalf("%v: %v\n%s", args, err, stderr)
		}
		got := fake.asked()
		if len(got) != 1 {
			t.Fatalf("asked %v, want one GET /reports/late-sales", got)
		}
		for _, want := range []string{"days=7", "horizon=45", "history=120", "fallback_curve=trial", "ppc_network_id=3"} {
			if !strings.Contains(got[0], want) {
				t.Errorf("%s does not carry %s", got[0], want)
			}
		}
	}
	fake := &lateSalesFake{body: lateSalesAnswerJSON}
	fake.start(t)
	if _, stderr, err := executeCommand("report", "late-sales", "--json"); err != nil {
		t.Fatalf("%v\n%s", err, stderr)
	}
	if got := fake.asked(); len(got) != 1 || !strings.HasSuffix(got[0], "/reports/late-sales?") {
		t.Errorf("a bare call asked %v, want no parameters", got)
	}
}

// TestLateSalesRefusesBadFlagsBeforeAsking: out-of-range numbers and an
// unknown curve are validation errors naming the flag and what it takes, and
// no request is made.
func TestLateSalesRefusesBadFlagsBeforeAsking(t *testing.T) {
	cases := []struct {
		args []string
		want string
	}{
		{[]string{"--days", "0"}, "--days 0"},
		{[]string{"--days", "61"}, "from 1 to 60"},
		{[]string{"--horizon", "2"}, "from 3 to 120"},
		{[]string{"--history", "400"}, "from 7 to 365"},
		{[]string{"--fallback-curve", "slow"}, "fast"},
		{[]string{"--period", "today"}, "period"},
	}
	for _, c := range cases {
		fake := &lateSalesFake{body: lateSalesAnswerJSON}
		fake.start(t)
		_, _, err := executeCommand(append([]string{"report", "late-sales", "--json"}, c.args...)...)
		if err == nil {
			t.Fatalf("%v was accepted", c.args)
		}
		if got := exitCodeForError(err); got != ExitValidation {
			t.Errorf("%v: exit %d, want %d (%v)", c.args, got, ExitValidation, err)
		}
		if !strings.Contains(err.Error(), c.want) {
			t.Errorf("%v: error %q does not say %q", c.args, err, c.want)
		}
		if got := fake.asked(); len(got) != 0 {
			t.Errorf("%v: asked %v before refusing", c.args, got)
		}
	}
}

// TestLateSalesViews: the default rows are the days then the Total; --by-source
// the sources, no traffic source named, then the Total; a curve with nothing
// measured says so on stderr.
func TestLateSalesViews(t *testing.T) {
	fake := &lateSalesFake{body: lateSalesAnswerJSON}
	fake.start(t)
	stdout, stderr, err := executeCommand("report", "late-sales", "--ndjson")
	if err != nil {
		t.Fatalf("%v\n%s", err, stderr)
	}
	var dates []string
	for _, line := range strings.Split(strings.TrimSpace(stdout), "\n") {
		var row map[string]interface{}
		if err := json.Unmarshal([]byte(line), &row); err != nil {
			t.Fatalf("line %q: %v", line, err)
		}
		dates = append(dates, row["date"].(string))
	}
	if strings.Join(dates, ",") != "2026-11-30,2026-12-01,Total" {
		t.Errorf("day rows %v", dates)
	}

	stdout, stderr, err = executeCommand("report", "late-sales", "--by-source", "--csv")
	if err != nil {
		t.Fatalf("%v\n%s", err, stderr)
	}
	for _, want := range []string{"source,basis,median_days", "Search,blended,1.3", "[no traffic source],account", "Total"} {
		if !strings.Contains(stdout, want) {
			t.Errorf("--by-source CSV lacks %q:\n%s", want, stdout)
		}
	}
	if !strings.Contains(stderr, "fallback curve") || !strings.Contains(stderr, "--fallback-curve") {
		t.Errorf("an unmeasured delay was not noted: %q", stderr)
	}
}

// TestLateSalesSaysWhenTheEstimateIsNotKnown: empty expected figures are
// named as not known yet, not left to read as nothing to come.
func TestLateSalesSaysWhenTheEstimateIsNotKnown(t *testing.T) {
	body := `{"data":{"days":[{"date":"2026-12-01","total_clicks":1000,"sales_seen":1,"estimate_known":false,"sales_expected":null}],` +
		`"sources":[],"totals":{"total_clicks":1000,"sales_seen":1,"estimate_known":false,"sales_expected":null},` +
		`"curve":{"basis":"preset","sales_measured":0,"sales_after_horizon":0}},"horizon_days":30}`
	fake := &lateSalesFake{body: body}
	fake.start(t)
	_, stderr, err := executeCommand("report", "late-sales", "--csv")
	if err != nil {
		t.Fatalf("%v\n%s", err, stderr)
	}
	if !strings.Contains(stderr, "not known yet") {
		t.Errorf("an unknown estimate was not noted: %q", stderr)
	}
	fake = &lateSalesFake{body: lateSalesAnswerJSON}
	fake.start(t)
	_, stderr, err = executeCommand("report", "late-sales", "--csv")
	if err != nil {
		t.Fatalf("%v\n%s", err, stderr)
	}
	if strings.Contains(stderr, "not known yet") {
		t.Errorf("a known estimate was noted as unknown: %q", stderr)
	}
}

// TestLateSalesOnAnOlderServer: a 404 names the version and what to read
// instead.
func TestLateSalesOnAnOlderServer(t *testing.T) {
	fake := &lateSalesFake{status: http.StatusNotFound, body: `{"error":true,"message":"Not found","status":404}`}
	fake.start(t)
	_, _, err := executeCommand("report", "late-sales", "--json")
	if err == nil {
		t.Fatal("a 404 succeeded")
	}
	if got := hintFor(err); !strings.Contains(got, "1.9.81") || !strings.Contains(got, "report timeseries") {
		t.Errorf("hint %q", got)
	}
}

// TestLateSalesIsAnMCPTool: the connector's tool runs the command.
func TestLateSalesIsAnMCPTool(t *testing.T) {
	fake := &lateSalesFake{body: lateSalesAnswerJSON}
	fake.start(t)
	if _, _, err := mcpExecute(t, "mcp", "call", "report_late_sales", "--input", `{"days":7,"ppc_network_id":"3"}`); err != nil {
		t.Fatalf("report_late_sales: %v", err)
	}
	if got := fake.asked(); len(got) != 1 || !strings.Contains(got[0], "days=7") || !strings.Contains(got[0], "ppc_network_id=3") {
		t.Errorf("the tool asked %v", got)
	}
}
