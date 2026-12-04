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

// claimsServer advertises the claims report (or not) and answers every other request with respond, recording each
// request's path and query.
func claimsServer(t *testing.T, advertise bool, respond func(q url.Values) (int, string)) func() []recordedRequest {
	t.Helper()
	var mu sync.Mutex
	var got []recordedRequest
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch {
		case strings.HasSuffix(r.URL.Path, "/capabilities"):
			features := `"staged_writes":true`
			if advertise {
				features += `,"report_claims":true`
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
		status, body := respond(r.URL.Query())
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

const claimsBody = `{"data":[
 {"ppc_network_id":3,"name":"Facebook","platform":"Meta","platform_window":"7-day click, 1-day engage-through, 1-day view","claimed_conversions":480,"view_through":120,"counted_conversions":480,"tracked_conversions":300,"extra_conversions":180,"over_claim":1.6,"likely_share":366.55,"likely_share_low":350,"likely_share_high":366.55,"claim_above_sales":false,"cpa_claimed":12.5,"cpa_tracked":20,"roas_claimed":4,"roas_tracked":2.5,"view_share":0.25},
 {"ppc_network_id":5,"name":"Google Ads","platform":"Google","platform_window":"30-day click","claimed_conversions":260,"view_through":null,"counted_conversions":260,"tracked_conversions":250,"extra_conversions":10,"over_claim":1.04,"likely_share":146.55,"likely_share_low":130,"likely_share_high":193.24,"claim_above_sales":false,"cpa_claimed":19.23,"cpa_tracked":20,"roas_claimed":2.6,"roas_tracked":2.4,"view_share":null}],
 "totals":{"conversions":1000,"claimed_sources_conversions":550,"other_conversions":450,"claimed":740,"extra_conversions":190,"over_claim":1.3455,"verdict":"over"},
 "click_only":false,"currency":"USD","other_currencies":[],"platforms":[]}`

func claimsAnswers(status int, body string) func(url.Values) (int, string) {
	return func(url.Values) (int, string) { return status, body }
}

// Every flag reaches the query as the server names it, and --json passes the answer on as the server sent it.
func TestReportClaimsSendsItsFlagsAndPassesTheAnswerOn(t *testing.T) {
	requests := claimsServer(t, true, claimsAnswers(200, claimsBody))
	stdout, stderr, err := executeCommand("report", "claims", "--claimed-conversions", "3:480, 5:260", "--claimed-revenue", "3:24000.5",
		"--claimed-view-through", "3:120,5:0", "--click-only", "--counting", "one", "--period", "last30", "--aff-campaign-id", "7", "--json")
	if err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	reqs := requests()
	if len(reqs) != 1 || reqs[0].path != "reports/claims" {
		t.Fatalf("want one GET reports/claims, got %v", reqs)
	}
	q := reqs[0].query
	want := map[string]string{"claimed_conversions": "3:480,5:260", "claimed_revenue": "3:24000.5", "claimed_view_through": "3:120,5:0",
		"click_only": "1", "counting": "one", "period": "last30", "aff_campaign_id": "7"}
	for k, v := range want {
		if q.Get(k) != v {
			t.Errorf("query %s = %q, want %q (%v)", k, q.Get(k), v, q)
		}
	}
	if q.Has("ppc_network_id") {
		t.Errorf("the claims name the sources; no ppc_network_id: %v", q)
	}
	var answer map[string]interface{}
	if err := json.Unmarshal([]byte(stdout), &answer); err != nil {
		t.Fatalf("--json prints the answer: %v\n%s", err, stdout)
	}
	if answer["totals"] == nil || answer["platforms"] == nil || stderr != "" {
		t.Errorf("--json keeps the whole answer and stderr empty; stderr %q, %s", stderr, stdout)
	}
}

// A table keeps the comparing columns, and one note under it says how far the claims run past the count.
func TestReportClaimsTableSaysHowFarTheClaimsRunOver(t *testing.T) {
	claimsServer(t, true, claimsAnswers(200, claimsBody))
	stdout, stderr, err := executeCommand("report", "claims", "--claimed-conversions", "3:480,5:260", "--table")
	if err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	if !strings.Contains(stdout, "Facebook") || strings.Contains(stdout, "platform_window") || strings.Contains(stdout, "engage-through") {
		t.Errorf("table: the comparing columns only:\n%s", stdout)
	}
	want := "The platforms claim 740; Prosper202 counted 550 from those sources (450 from sources not claimed, 1000 in all): 1.3455x, 190 more than Prosper202 counted."
	if !strings.Contains(stderr, want) {
		t.Errorf("stderr = %q, want it to contain %q", stderr, want)
	}
}

// Claims against sources that counted nothing, while others sold, are an over-claim, never "nothing to compare".
func TestReportClaimsNoteOnClaimsAgainstNoSalesFromTheirSources(t *testing.T) {
	over := "over"
	note := claimsSummaryNote(claimsTotals{
		Conversions: "40", ClaimedSources: "0", OtherConversions: "40", Claimed: "50", Verdict: &over,
	}, false)
	want := "The platforms claim 50; Prosper202 counted 0 from those sources (40 from sources not claimed, 40 in all): none from the claimed sources, so check that their conversions reach Prosper202."
	if note != want {
		t.Errorf("note = %q, want %q", note, want)
	}
}

// Each claim flag's help reads as a sentence.
func TestReportClaimsFlagHelpReads(t *testing.T) {
	for _, f := range claimFlags {
		usage := reportClaimsCmd.Flags().Lookup(f.flag).Usage
		if strings.Contains(strings.ToLower(usage), "the the") {
			t.Errorf("--%s help: %q", f.flag, usage)
		}
	}
}

// What the server would refuse is refused before any request, as a validation error with a next step.
func TestReportClaimsRefusesBadClaimsBeforeAnyRequest(t *testing.T) {
	cases := []struct {
		args []string
		says string
	}{
		{nil, "--claimed-conversions is required"},
		{[]string{"--claimed-conversions", "3=480"}, `invalid --claimed-conversions entry "3=480"`},
		{[]string{"--claimed-conversions", "3:1,234"}, `invalid --claimed-conversions entry "234"`},
		{[]string{"--claimed-conversions", "0:5"}, `entry "0:5"`},
		{[]string{"--claimed-conversions", "3:-5"}, `entry "3:-5"`},
		{[]string{"--claimed-conversions", "3:5.12345"}, `entry "3:5.12345"`},
		{[]string{"--claimed-conversions", "3:5,3:6"}, "traffic source 3 is named twice"},
		{[]string{"--claimed-conversions", "3:5", "--claimed-revenue", "4:50"}, "--claimed-revenue names traffic source 4"},
		{[]string{"--claimed-conversions", "3:5", "--click-only"}, "--click-only takes view-through out"},
		{[]string{"--claimed-conversions", "3:5,5:7", "--claimed-view-through", "3:1", "--click-only"}, "missing --claimed-view-through for sources 5"},
		{[]string{"--claimed-conversions", "3:1000000000000.1"}, "is above 1000000000000"},
		{[]string{"--claimed-conversions", "3:4", "--claimed-view-through", "3:5"}, "is more than its claimed conversions"},
		{[]string{"--claimed-conversions", "3:5", "--counting", "all"}, `invalid --counting "all"`},
		{[]string{"--claimed-conversions", "3:5", "--ppc-network-id", "3"}, "--ppc-network-id is not a filter of this report"},
		{[]string{"--claimed-conversions", "1:1,2:1,3:1,4:1,5:1,6:1,7:1,8:1,9:1,10:1,11:1,12:1,13:1,14:1,15:1,16:1,17:1,18:1,19:1,20:1,21:1"}, "at most 20"},
	}
	for _, c := range cases {
		requests := claimsServer(t, true, claimsAnswers(200, claimsBody))
		_, _, err := executeCommand(append([]string{"report", "claims"}, c.args...)...)
		if err == nil || exitCodeForError(err) != ExitValidation || !strings.Contains(err.Error(), c.says) {
			t.Errorf("%q: want a validation error saying %q, got %v", c.args, c.says, err)
			continue
		}
		if hintFor(err) == "" {
			t.Errorf("%q: the refusal names no next step", c.args)
		}
		if n := len(requests()); n != 0 {
			t.Errorf("%q: refused after %d request(s)", c.args, n)
		}
	}
}

// A server without the report answers 404; the error says which upgrade adds it.
func TestReportClaimsOnAnOlderServerNamesTheUpgrade(t *testing.T) {
	claimsServer(t, false, claimsAnswers(404, `{"error":true,"message":"Not found","status":404}`))
	_, _, err := executeCommand("report", "claims", "--claimed-conversions", "3:480")
	if err == nil || !strings.Contains(hintFor(err), "features.report_claims") || !strings.Contains(hintFor(err), "1.9.81") {
		t.Fatalf("want the upgrade named, got %v (hint %q)", err, hintFor(err))
	}
}

// The server's own refusal (a source not in the account) reaches the caller as a validation error.
func TestReportClaimsPassesTheServersRefusalOn(t *testing.T) {
	claimsServer(t, true, claimsAnswers(422, `{"error":true,"message":"Unknown traffic source","status":422,"field_errors":{"claimed_conversions":"No traffic source 9 in this account; ids are from `+"`p202 ppc-network list`"+`"}}`))
	_, _, err := executeCommand("report", "claims", "--claimed-conversions", "9:480")
	if err == nil || exitCodeForError(err) != ExitValidation || !strings.Contains(err.Error(), "No traffic source 9") {
		t.Fatalf("want the 422 as a validation error naming the source, got %v", err)
	}
}
