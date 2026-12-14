package cmd

import (
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"
)

type healthRequest struct {
	method, path string
	body         map[string]interface{}
}

// healthServer advertises the account health check (or not) and answers every other request with status and body,
// recording each request's method, path and decoded body.
func healthServer(t *testing.T, advertise bool, status int, body string) func() []healthRequest {
	t.Helper()
	var mu sync.Mutex
	var got []healthRequest
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch {
		case strings.HasSuffix(r.URL.Path, "/capabilities"):
			features := `"staged_writes":true`
			if advertise {
				features += `,"account_health":true`
			}
			_, _ = w.Write([]byte(`{"data":{"features":{` + features + `}}}`))
			return
		case strings.HasSuffix(r.URL.Path, "/versions"):
			_, _ = w.Write([]byte(`{"data":{"current":"v3","supported":["v3"]}}`))
			return
		}
		raw, _ := io.ReadAll(r.Body)
		req := healthRequest{method: r.Method, path: strings.TrimPrefix(r.URL.Path, "/api/v3/")}
		_ = json.Unmarshal(raw, &req.body)
		mu.Lock()
		got = append(got, req)
		mu.Unlock()
		w.WriteHeader(status)
		_, _ = w.Write([]byte(body))
	}))
	t.Cleanup(srv.Close)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	return func() []healthRequest {
		mu.Lock()
		defer mu.Unlock()
		return append([]healthRequest(nil), got...)
	}
}

const healthExport = "Campaign report\nCampaign,Cost,Conversions\nBrand,10.00,1\n"

const healthAnswer = `{"data":{"score":72,"raw_score":72,"grade":"Needs work","min_checks":8,"checked":12,"total":55,"pass":7,"review":3,"fix":2,"not_checked":43,"not_applicable":0,
 "currency":"USD","totals":{"cost":140,"conversions":4,"cost_per_conversion":35,"from":"keywords"},"skipped":[{"what":"rows with no campaign","count":2}],
 "tracked":{"traffic_source":{"id":3,"name":"Google Ads"},"ppc_account":{"id":9,"name":"Acme","from":"export"},"export_accounts":["Acme"],
  "keywords":{"matched":2,"in_several_places":2,"too_few_clicks":1,"too_many_clicks":1,"not_found":1,"truncated":false},
  "campaigns":{"matched_by_utm_campaign":0,"matched_by_keywords":1,"not_matched":1},"clicks":{"google":40,"prosper202":36},
  "conversions":{"google":10,"used":4,"revenue_currency":"EUR","revenue_currency_matches":false},
  "window":{"time_zone":"America/New_York","time_zone_from":"prosper202","sales_arrived_share":0.82,"delay_basis":"preset","sales_may_still_arrive":true}},
 "checks":[],"fix_list":"Fix first\n1. Pause the keywords spending with no sales\n"}}`

func writeHealthExport(t *testing.T, content string) string {
	t.Helper()
	path := filepath.Join(t.TempDir(), "export.csv")
	if err := os.WriteFile(path, []byte(content), 0o600); err != nil {
		t.Fatal(err)
	}
	return path
}

// The export goes as text and the ids as JSON numbers, in one POST, and --json passes the answer on as sent.
func TestReportAccountHealthSendsTheExportAndPassesTheAnswerOn(t *testing.T) {
	requests := healthServer(t, true, 200, healthAnswer)
	stdout, stderr, err := executeCommand("report", "account-health", "--file", writeHealthExport(t, healthExport),
		"--ppc-network-id", "3", "--ppc-account-id", "9", "--time-from", "2026-11-01", "--time-to", "2026-11-30", "--json")
	if err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	reqs := requests()
	if len(reqs) != 1 || reqs[0].method != "POST" || reqs[0].path != "reports/account-health" {
		t.Fatalf("want one POST reports/account-health, got %v", reqs)
	}
	b := reqs[0].body
	if b["export"] != healthExport || b["ppc_network_id"] != float64(3) || b["ppc_account_id"] != float64(9) ||
		b["time_from"] != "2026-11-01" || b["time_to"] != "2026-11-30" || len(b) != 5 {
		t.Errorf("body %v", b)
	}
	var answer struct {
		Data map[string]interface{} `json:"data"`
	}
	if err := json.Unmarshal([]byte(stdout), &answer); err != nil || answer.Data["fix_list"] == nil || answer.Data["tracked"] == nil {
		t.Errorf("--json prints the answer: %v\n%s", err, stdout)
	}
}

// --export-time-zone goes in the body as export_time_zone, beside the source.
func TestReportAccountHealthSendsTheExportsTimeZone(t *testing.T) {
	requests := healthServer(t, true, 200, healthAnswer)
	if _, stderr, err := executeCommand("report", "account-health", "--export", healthExport, "--ppc-network-id", "3",
		"--export-time-zone", "Pacific/Kiritimati", "--json"); err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	reqs := requests()
	if len(reqs) != 1 || reqs[0].body["export_time_zone"] != "Pacific/Kiritimati" || len(reqs[0].body) != 3 {
		t.Fatalf("want export, ppc_network_id and export_time_zone, got %v", reqs)
	}
}

// With no source the body is the export alone, and --export carries the text itself.
func TestReportAccountHealthExportFlagCarriesTheText(t *testing.T) {
	requests := healthServer(t, true, 200, healthAnswer)
	if _, stderr, err := executeCommand("report", "account-health", "--export", healthExport, "--json"); err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	reqs := requests()
	if len(reqs) != 1 || len(reqs[0].body) != 1 || reqs[0].body["export"] != healthExport {
		t.Fatalf("want a body with the export alone, got %v", reqs)
	}
}

// The text output leads with the score, says whose sales the waste was judged on, and ends with the fix list.
func TestReportAccountHealthTextSaysTheScoreAndTheFixes(t *testing.T) {
	healthServer(t, true, 200, healthAnswer)
	stdout, stderr, err := executeCommand("report", "account-health", "--file", writeHealthExport(t, healthExport), "--ppc-network-id", "3")
	if err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	for _, want := range []string{
		"Score 72/100: Needs work\n",
		"12 of 55 checks ran: 7 pass, 3 to review, 2 to fix; 43 need data the export does not hold",
		"Spend 140 USD, 4 conversions, 35 each (from the keywords)",
		"Waste checks judged on the tracked sales of Google Ads > Acme (the account the export names): 4 conversions in place of Google's 10; keywords 2 matched, 2 in several places, 1 with under half of Google's clicks, 1 with over one and a half times them, 1 not found",
		"Clicks over the dates (America/New_York, Prosper202's zone; pass --export-time-zone if the Google Ads account's differs): Prosper202 36, Google 40\n",
		"Prosper202's revenue is in EUR, not USD: conversion value is Google's throughout\n",
		"About 82% of the dates' sales are expected in by now, by an assumed click-to-sale delay (too few sales measured); the rest may still arrive\n",
		"Skipped: rows with no campaign (2)",
		"Fix first\n1. Pause the keywords spending with no sales\n",
	} {
		if !strings.Contains(stdout, want) {
			t.Errorf("stdout lacks %q:\n%s", want, stdout)
		}
	}
	if !strings.HasPrefix(stdout, "Score 72/100") {
		t.Errorf("the score comes first:\n%s", stdout)
	}
}

// What the server would refuse is refused before any request, as a validation error with a next step.
func TestReportAccountHealthRefusesBadInputBeforeAnyRequest(t *testing.T) {
	good := writeHealthExport(t, healthExport)
	notUTF8 := writeHealthExport(t, "Campaign,Cost\n\xff\xfe,1\n")
	big := writeHealthExport(t, strings.Repeat("a", accountHealthMaxBytes+1))
	cases := []struct {
		args []string
		says string
	}{
		{nil, "--file is required"},
		{[]string{"--file", good, "--export", healthExport}, "--file and --export both give the export"},
		{[]string{"--export", "  "}, "--export was given an empty value"},
		{[]string{"--file", filepath.Join(t.TempDir(), "missing.csv")}, "reading "},
		{[]string{"--file", notUTF8}, "is not UTF-8 text"},
		{[]string{"--file", big}, "is over 4194304 bytes"},
		{[]string{"--file", good, "--ppc-network-id", "0"}, `--ppc-network-id "0" is not a traffic source id`},
		{[]string{"--file", good, "--ppc-network-id", "3x"}, `--ppc-network-id "3x"`},
		{[]string{"--file", good, "--ppc-network-id", "16777216"}, `--ppc-network-id "16777216"`},
		{[]string{"--file", good, "--ppc-account-id", "9"}, "--ppc-account-id needs --ppc-network-id"},
		{[]string{"--file", good, "--time-from", "2026-11-01"}, "--time-from applies with --ppc-network-id only"},
		{[]string{"--file", good, "--period", "last30"}, "--period applies with --ppc-network-id only"},
		{[]string{"--file", good, "--ppc-network-id", "3", "--time-to", " "}, "--time-to was given an empty value"},
		{[]string{"--file", good, "--export-time-zone", "America/New_York"}, "--export-time-zone applies with --ppc-network-id only"},
		{[]string{"--file", good, "--ppc-network-id", "3", "--export-time-zone", " "}, "--export-time-zone was given an empty value"},
		{[]string{"--file", good, "--ppc-network-id", "3", "--period", "last30", "--export-time-zone", "UTC"}, "--export-time-zone applies to dates, not to --period"},
	}
	for _, c := range cases {
		requests := healthServer(t, true, 200, healthAnswer)
		_, _, err := executeCommand(append([]string{"report", "account-health"}, c.args...)...)
		if err == nil || !strings.Contains(err.Error(), c.says) {
			t.Errorf("%v: err = %v, want it to say %q", c.args, err, c.says)
			continue
		}
		if exitCodeForError(err) != ExitValidation || hintFor(err) == "" {
			t.Errorf("%v: exit %d, hint %q: want a validation error with a hint", c.args, exitCodeForError(err), hintFor(err))
		}
		if reqs := requests(); len(reqs) != 0 {
			t.Errorf("%v: refused input still sent %v", c.args, reqs)
		}
	}
}

// A server older than the check answers 404; the error names the version that has it.
func TestReportAccountHealthOnAnOlderServerSaysWhichVersionHasIt(t *testing.T) {
	healthServer(t, false, 404, `{"error":true,"message":"Not found","status":404}`)
	_, _, err := executeCommand("report", "account-health", "--file", writeHealthExport(t, healthExport))
	if err == nil || !strings.Contains(hintFor(err), "1.9.81 or later") {
		t.Fatalf("err = %v, hint %q", err, hintFor(err))
	}
}

// A 422 from the server keeps its field, as every API failure does.
func TestReportAccountHealthPassesTheServersRefusalOn(t *testing.T) {
	healthServer(t, true, 422, `{"error":true,"message":"Invalid export","status":422,"field_errors":{"export":"No report header found"}}`)
	_, _, err := executeCommand("report", "account-health", "--file", writeHealthExport(t, healthExport))
	if err == nil || exitCodeForError(err) != ExitValidation || !strings.Contains(err.Error(), "export") {
		t.Fatalf("err = %v, exit %d", err, exitCodeForError(err))
	}
}

// An answer that is not a check is a server error, not an empty report.
func TestReportAccountHealthRefusesAnAnswerThatIsNoCheck(t *testing.T) {
	healthServer(t, true, 200, `{"data":{"score":1}}`)
	stdout, _, err := executeCommand("report", "account-health", "--file", writeHealthExport(t, healthExport))
	if err == nil || exitCodeForError(err) != ExitServer || stdout != "" {
		t.Fatalf("err = %v, exit %d, stdout %q", err, exitCodeForError(err), stdout)
	}
}
