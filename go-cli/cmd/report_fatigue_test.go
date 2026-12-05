package cmd

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

const fatigueBody = `{"data":[
 {"name":"spring-video","id":3,"status":"worn","change_per_week":-0.21,"chance_falling":0.99,"rate_at_launch":0.031,"rate_7d":0.012,"cost_per_sale_now":61.5,"new_ad_live_by":"2026-11-28","spend_7d":312.4},
 {"name":"pricey-carousel","id":5,"status":"over_target","change_per_week":0.0,"chance_falling":0.5,"rate_at_launch":0.01,"rate_7d":0.01,"cost_per_sale_now":95,"new_ad_live_by":"2026-11-28","spend_7d":200},
 {"name":"static-banner","id":4,"status":"holding","change_per_week":0.01,"chance_falling":0.41,"rate_at_launch":0.02,"rate_7d":0.02,"cost_per_sale_now":30,"new_ad_live_by":null,"spend_7d":120}],
 "summary":{"ads":3,"worn":1,"statuses":{"worn":1,"over_target":1,"wearing":0,"holding":1,"rising":0,"thin":0,"off":0},"wear_cost_7d":187.25},
 "by":"utm_content","currency":"USD","truncated":false,"today_left_out":true,
 "ads_without_sales":1,"ads_without_sales_note":"No click carries these ads in its ad_id variable.",
 "sales_settled_note":"Days after 2026-11-29 are left out of each ad's trend and 7-day figures while their sales come in."}`

func fatigueServer(t *testing.T, got *map[string]string, path *string) *httptest.Server {
	t.Helper()
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		*path = r.URL.Path
		*got = map[string]string{}
		for k := range r.URL.Query() {
			(*got)[k] = r.URL.Query().Get(k)
		}
		_, _ = w.Write([]byte(fatigueBody))
	}))
	t.Cleanup(srv.Close)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	return srv
}

func TestReportFatigueSendsItsFlagsAndNotesTheWear(t *testing.T) {
	var got map[string]string
	var path string
	fatigueServer(t, &got, &path)

	stdout, stderr, err := executeCommand("report", "fatigue", "--by", "utm_content", "--target", "40.5", "--lead", "07",
		"--period", "last90", "--aff-campaign-id", "9")
	if err != nil {
		t.Fatalf("report fatigue: %v", err)
	}
	if path != "/api/v3/reports/fatigue" {
		t.Errorf("path = %s", path)
	}
	for k, v := range map[string]string{"by": "utm_content", "target": "40.5", "lead": "7", "period": "last90", "aff_campaign_id": "9"} {
		if got[k] != v {
			t.Errorf("query %s = %q, want %q (sent %v)", k, got[k], v, got)
		}
	}
	if !strings.Contains(stdout, "spring-video") || !strings.Contains(stdout, "worn") || !strings.Contains(stdout, "over_target") {
		t.Errorf("the table lists each ad and its status, got %s", stdout)
	}
	for _, want := range []string{"1 worn out, 0 wearing, 1 over target.", "187.25 USD", "No click carries these ads", "Days after 2026-11-29 are left out", "Today is left out"} {
		if !strings.Contains(stderr, want) {
			t.Errorf("the note under the table should say %q, got %q", want, stderr)
		}
	}

	stdout, stderr, err = executeCommand("report", "fatigue", "--json")
	if err != nil {
		t.Fatalf("report fatigue --json: %v", err)
	}
	var answer struct {
		TodayLeftOut bool `json:"today_left_out"`
	}
	if err := json.Unmarshal([]byte(stdout), &answer); err != nil || !answer.TodayLeftOut || stderr != "" {
		t.Errorf("--json answers the server's answer as is with nothing on stderr, got %s / %q", stdout, stderr)
	}
	if _, ok := got["by"]; ok {
		t.Errorf("no --by sends no by, so the server picks: sent %v", got)
	}
}

// A window that ended before today left nothing of today out, and the note
// says nothing of it.
func TestFatigueNoteSaysTodayIsLeftOutOnlyWhenItWas(t *testing.T) {
	if note := fatigueNote(0, 0, 0, nil, "USD", false, false, ""); strings.Contains(note, "Today") {
		t.Errorf("a window ending before today: %q", note)
	}
	if note := fatigueNote(0, 0, 0, nil, "USD", false, true, ""); !strings.Contains(note, "Today is left out") {
		t.Errorf("a window reaching today: %q", note)
	}
}

// Every value the server would refuse is refused here, naming the flag,
// before a client is built (nothing is configured).
func TestReportFatigueRefusesBadFlagsBeforeAnyRequest(t *testing.T) {
	setTestHome(t, t.TempDir())
	for _, args := range [][]string{
		{"--by", "keyword"},
		{"--by", "AD"},
		{"--target", "0"},
		{"--target", "-5"},
		{"--target", "1e3"},
		{"--target", "12,50"},
		{"--target", "forty"},
		{"--lead", "61"},
		{"--lead", "-1"},
		{"--lead", "2.5"},
		{"--by", "ad", "--keyword", "shoes"},
		{"--by", "ad", "--aff-campaign-id", "3"},
	} {
		_, _, err := executeCommand(append([]string{"report", "fatigue"}, args...)...)
		if err == nil || exitCodeForError(err) != ExitValidation || strings.Contains(err.Error(), "no URL configured") {
			t.Errorf("%v: want a validation refusal before any request, got %v", args, err)
			continue
		}
		flag := strings.TrimPrefix(args[len(args)-2], "--")
		if args[0] == "--by" && len(args) == 2 {
			flag = "by"
		}
		if !strings.Contains(canonicalFlags(err.Error()), "--"+flag) {
			t.Errorf("%v: the refusal should name --%s, got %q", args, flag, canonicalFlags(err.Error()))
		}
	}
	_, _, err := executeCommand("report", "fatigue", "--by", "ad", "--keyword", "shoes")
	if h := hintFor(err); !strings.Contains(h, "--by utm_content") || !strings.Contains(h, "--keyword") {
		t.Errorf("the by=ad refusal should say how to filter, got %q", h)
	}
}

func TestReportFatigueOnAServerWithoutItSaysSo(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(http.StatusNotFound)
		_, _ = w.Write([]byte(`{"error":true,"message":"Not found","status":404}`))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	_, _, err := executeCommand("report", "fatigue")
	if err == nil || !strings.Contains(hintFor(err), "no GET /reports/fatigue") {
		t.Errorf("a 404 must say the server predates the report: %v / %q", err, hintFor(err))
	}
}
