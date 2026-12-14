package cmd

import (
	"net/http"
	"net/http/httptest"
	"strings"
	"sync"
	"testing"
)

const clientReportBody = `{"data":{"headline":"Leads up 12%."},"client":"Acme","prepared_by":null,
 "text":"Acme: Ad performance report, November 2026\n\nLeads up 12%.\n","html":"<!doctype html>\n<title>Acme</title>\n",
 "window":{"time_from":1,"time_to":2},"previous_window":{"time_from":0,"time_to":0}}`

// clientReportServer answers GET /reports/client with body and records each query.
func clientReportServer(t *testing.T, status int, body string) *[]map[string]string {
	t.Helper()
	var mu sync.Mutex
	var asked []map[string]string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if !strings.HasSuffix(r.URL.Path, "/reports/client") {
			w.WriteHeader(http.StatusNotFound)
			_, _ = w.Write([]byte(`{"error":true,"message":"Not found","status":404}`))
			return
		}
		q := map[string]string{}
		for k := range r.URL.Query() {
			q[k] = r.URL.Query().Get(k)
		}
		mu.Lock()
		asked = append(asked, q)
		mu.Unlock()
		w.WriteHeader(status)
		_, _ = w.Write([]byte(body))
	}))
	t.Cleanup(srv.Close)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	return &asked
}

func TestReportClientPrintsTheTextAndSendsItsOptions(t *testing.T) {
	asked := clientReportServer(t, http.StatusOK, clientReportBody)
	stdout, _, err := executeCommand("report", "client", "--period", "lastmonth", "--goal", "CPA", "--target", "25",
		"--client", "Acme", "--prepared-by", "Sam Lee", "--conversion-word", "lead", "--aff-campaign-id", "7")
	if err != nil {
		t.Fatalf("report client: %v", err)
	}
	if stdout != "Acme: Ad performance report, November 2026\n\nLeads up 12%.\n" {
		t.Errorf("stdout = %q, want the report's text as served", stdout)
	}
	want := map[string]string{"period": "lastmonth", "goal": "cpa", "target": "25", "client": "Acme",
		"prepared_by": "Sam Lee", "conversion_word": "lead", "aff_campaign_id": "7"}
	if len(*asked) != 1 {
		t.Fatalf("%d requests, want 1", len(*asked))
	}
	for k, v := range want {
		if (*asked)[0][k] != v {
			t.Errorf("query %s = %q, want %q (sent %v)", k, (*asked)[0][k], v, (*asked)[0])
		}
	}
	if _, ok := (*asked)[0]["html"]; ok {
		t.Errorf("html asked for without --html: %v", (*asked)[0])
	}
}

func TestReportClientHTMLAndJSON(t *testing.T) {
	asked := clientReportServer(t, http.StatusOK, clientReportBody)
	stdout, _, err := executeCommand("report", "client", "--time-from", "2026-11-01", "--time-to", "2026-11-30", "--html")
	if err != nil {
		t.Fatalf("report client --html: %v", err)
	}
	if !strings.HasPrefix(stdout, "<!doctype html>") || (*asked)[0]["html"] != "1" {
		t.Errorf("--html: stdout %q, query %v; want the document, asked for with html=1", stdout, (*asked)[0])
	}
	stdout, _, err = executeCommand("report", "client", "--period", "last30", "--json")
	if err != nil {
		t.Fatalf("report client --json: %v", err)
	}
	if !strings.Contains(stdout, `"headline"`) || !strings.Contains(stdout, `"previous_window"`) {
		t.Errorf("--json must answer the report as served, got %s", stdout)
	}
}

func TestReportClientHTMLWinsOverAnImpliedFormatOnly(t *testing.T) {
	clientReportServer(t, http.StatusOK, clientReportBody)
	t.Setenv("P202_OUTPUT", "json")
	stdout, _, err := executeCommand("report", "client", "--period", "last30", "--html")
	if err != nil || !strings.HasPrefix(stdout, "<!doctype html>") {
		t.Errorf("--html under P202_OUTPUT=json: %v, stdout %q; want the document", err, stdout)
	}
	stdout, _, err = executeCommand("report", "client", "--period", "last30")
	if err != nil || !strings.Contains(stdout, `"headline"`) {
		t.Errorf("P202_OUTPUT=json without --html: %v, stdout %q; want the JSON answer", err, stdout)
	}
	stdout, _, err = executeCommand("report", "client", "--period", "last30", "--html", "--json")
	if err != nil || !strings.Contains(stdout, `"headline"`) {
		t.Errorf("--html --json: %v, stdout %q; want the JSON answer", err, stdout)
	}
}

func TestReportClientRefusesBeforeAnyRequest(t *testing.T) {
	setTestHome(t, t.TempDir()) // nothing configured: a refusal comes before the client is built
	cases := []struct {
		args []string
		says string
		hint string
	}{
		{[]string{"--time-from", "2026-11-01"}, "window with both ends", "--time-to"},
		{[]string{"--time-to", "2026-11-30"}, "window with both ends", "last month"},
		{[]string{"--show", "leads"}, "not a count a client report can state", "--show real"},
		{[]string{"--period", "alltime"}, "no period before it", "--period lastyear"},
		{[]string{"--period", "last30", "--target", "25"}, "--target needs --goal", "--goal cpa --target 25"},
		{[]string{"--period", "last30", "--goal", "cpa", "--target", "$25"}, "not a number above 0", "no currency sign"},
		{[]string{"--period", "last30", "--goal", "cpa", "--target", "0.00"}, "not a number above 0", ""},
		{[]string{"--period", "last30", "--goal", "cheap"}, "cheap", "cpa"},
		{[]string{"--period", "last30", "--client", strings.Repeat("é", 101)}, "longer than 100 characters", ""},
	}
	for _, c := range cases {
		_, _, err := executeCommand(append([]string{"report", "client"}, c.args...)...)
		if err == nil || exitCodeForError(err) != ExitValidation || strings.Contains(err.Error(), "no URL configured") {
			t.Errorf("%q: want a validation refusal before any request, got %v", c.args, err)
			continue
		}
		if !strings.Contains(err.Error(), c.says) {
			t.Errorf("%q: error %q does not say %q", c.args, err.Error(), c.says)
		}
		if c.hint != "" && !strings.Contains(err.Error()+" "+hintFor(err), c.hint) {
			t.Errorf("%q: hint %q does not name %q", c.args, hintFor(err), c.hint)
		}
	}
}

func TestReportClientPassesTheServersRefusalOn(t *testing.T) {
	clientReportServer(t, http.StatusUnprocessableEntity,
		`{"error":true,"message":"Invalid conversion_word","status":422,"field_errors":{"conversion_word":"A word or two of letters"}}`)
	_, _, err := executeCommand("report", "client", "--period", "last30", "--conversion-word", "lead!")
	if err == nil || exitCodeForError(err) != ExitValidation {
		t.Fatalf("a 422 is a validation failure, got %v", err)
	}
}

func TestReportClientOnAServerWithoutItSaysSo(t *testing.T) {
	clientReportServer(t, http.StatusNotFound, `{"error":true,"message":"Not found","status":404}`)
	_, _, err := executeCommand("report", "client", "--period", "last30")
	if err == nil || !strings.Contains(hintFor(err), "no GET /reports/client") {
		t.Errorf("a 404 must say the server predates the report: %v / %q", err, hintFor(err))
	}
}

func TestReportClientWithNoWindowLeavesItToTheServer(t *testing.T) {
	asked := clientReportServer(t, http.StatusOK, clientReportBody)
	if _, _, err := executeCommand("report", "client", "--show", "real"); err != nil {
		t.Fatalf("report client with no window: %v", err)
	}
	q := (*asked)[0]
	for _, k := range []string{"period", "time_from", "time_to"} {
		if _, ok := q[k]; ok {
			t.Errorf("sent %s with no window asked for (%v): the server's default is last month", k, q)
		}
	}
	if q["show"] != "real" {
		t.Errorf("show = %q, want real", q["show"])
	}
}
