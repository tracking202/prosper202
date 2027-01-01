package cmd

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"reflect"
	"slices"
	"strconv"
	"strings"
	"sync"
	"testing"
)

// auditedInstall is an install with one of each problem; a test changes what it answers.
type auditedInstall struct {
	mu      sync.Mutex
	answers map[string]string
	status  map[string]int
	calls   []string
	each    func(r *http.Request) (string, bool) // answers before the rest when it says so
}

func auditInstall(t *testing.T) *auditedInstall {
	t.Helper()
	f := &auditedInstall{status: map[string]int{}, answers: map[string]string{
		"GET reports/breakdown campaign":     `{"data":[{"id":1,"total_clicks":50,"total_leads":0},{"id":2,"total_clicks":900,"total_leads":3}],"truncated":false}`,
		"GET reports/breakdown landing_page": `{"data":[{"id":4,"total_clicks":12,"total_leads":0}],"truncated":false}`,
		"GET trackers":                       auditList(`{"tracker_id":1,"aff_campaign_id":1,"ppc_account_id":7}`, `{"tracker_id":2,"aff_campaign_id":2,"ppc_account_id":7}`, `{"tracker_id":3,"aff_campaign_id":2,"ppc_account_id":8}`),
		"GET trackers/1/url":                 auditURL(1, ""),
		"GET trackers/2/url":                 auditURL(2, "&t202kw=&c1="),
		"GET trackers/3/url":                 auditURL(3, "&t202kw={keyword}"),
		"GET rotators":                       auditList(),
		"GET landing-pages":                  auditList(`{"landing_page_id":4,"landing_page_nickname":"Busy"}`),
		"GET campaigns":                      auditList(auditCampaign(1, "https://ok.example/a", 0), auditCampaign(2, "https://ok.example/b", 0)),
		"GET setup/tracking-check":           `{"data":{"status":"working","summary":"ok","checks":[{"id":"click","status":"ok","message":"Clicks are arriving."},{"id":"test","status":"waiting","message":"none"}]}}`,
	}}
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		key := r.Method + " " + strings.TrimPrefix(r.URL.Path, "/api/v3/")
		if b := r.URL.Query().Get("breakdown"); b != "" {
			key += " " + b
		}
		f.mu.Lock()
		defer f.mu.Unlock()
		f.calls = append(f.calls, key)
		if code := f.status[key]; code != 0 {
			w.WriteHeader(code)
			category := map[int]string{http.StatusPaymentRequired: "licence"}[code]
			_, _ = fmt.Fprintf(w, `{"error":true,"status":%d,"message":"refused","category":%q}`, code, category)
			return
		}
		if f.each != nil {
			if answer, ok := f.each(r); ok {
				_, _ = io.WriteString(w, answer)
				return
			}
		}
		if answer, ok := f.answers[key]; ok {
			_, _ = io.WriteString(w, answer)
			return
		}
		if key == "POST trackers/check-links" {
			f.checkLinks(t, w, r)
			return
		}
		w.WriteHeader(http.StatusNotFound)
		_, _ = io.WriteString(w, `{"error":true,"status":404,"message":"not found"}`)
	}))
	t.Cleanup(srv.Close)
	home := t.TempDir()
	setTestHome(t, home)
	writeTestConfig(t, home, srv.URL, "test-key")
	stubAuditHosts(t, func(host string) error { return nil })
	return f
}

// checkLinks answers each link in order: a link ending bad breaks, one ending shared warns as every such link does.
func (f *auditedInstall) checkLinks(t *testing.T, w http.ResponseWriter, r *http.Request) {
	var body struct {
		Links []string `json:"links"`
	}
	if err := json.NewDecoder(r.Body).Decode(&body); err != nil {
		t.Error(err)
	}
	links := make([]map[string]interface{}, len(body.Links))
	for i, l := range body.Links {
		issues := []map[string]interface{}{{"severity": "info", "code": "nokeyword", "text": "only information", "fix": nil, "count": 1}}
		if strings.HasSuffix(l, "bad") {
			issues = append(issues, map[string]interface{}{"severity": "break", "code": "notracker", "text": "names no tracker", "count": 1})
		}
		if strings.HasSuffix(l, "shared") {
			issues = append(issues, map[string]interface{}{"severity": "warn", "code": "http", "text": "Uses http", "count": 1})
		}
		links[i] = map[string]interface{}{"link": l, "kind": "url", "status": "ok", "issues": issues,
			"tracker": map[string]interface{}{"tracker_id": 1, "campaign": "Offer", "traffic_source": "Native"}}
	}
	_ = json.NewEncoder(w).Encode(map[string]interface{}{"data": map[string]interface{}{"links": links, "total": len(links)}})
}

func auditList(rows ...string) string {
	return fmt.Sprintf(`{"data":[%s],"pagination":{"total":%d,"limit":100,"offset":0}}`, strings.Join(rows, ","), len(rows))
}

func auditURL(id int, params string) string {
	return fmt.Sprintf(`{"data":{"tracker_id":%d,"direct_url":"https://t.example/dl.php?t202id=%d%s","tracking_params":"?t202id=%d%s"}}`, id, id, params, id, params)
}

func auditCampaign(id int, offer string, rotate int, more ...string) string {
	row := map[string]interface{}{"aff_campaign_id": id, "aff_campaign_name": "C" + strconv.Itoa(id), "aff_campaign_url": offer, "aff_campaign_rotate": rotate}
	for i, u := range more {
		row[campaignURLFields[i+1]] = u
	}
	b, err := json.Marshal(row)
	if err != nil {
		panic(err)
	}
	return string(b)
}

// stubAuditHosts answers name lookups with fails's error; a name it lets through connects to a local listener.
func stubAuditHosts(t *testing.T, fails func(host string) error) {
	t.Helper()
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { ln.Close() })
	go func() {
		for {
			conn, err := ln.Accept()
			if err != nil {
				return
			}
			conn.Close()
		}
	}()
	old := checkURLsNet
	t.Cleanup(func() { checkURLsNet = old })
	checkURLsNet = urlProbe{
		lookupHost: func(_ context.Context, host string) ([]string, error) {
			if err := fails(host); err != nil {
				return nil, err
			}
			return []string{"192.0.2.1"}, nil
		},
		dial: func(ctx context.Context, network, _ string) (net.Conn, error) {
			return (&net.Dialer{}).DialContext(ctx, network, ln.Addr().String())
		},
	}
}

func runAudit(t *testing.T, args ...string) (auditReport, error) {
	t.Helper()
	out, _, err := executeCommand(append([]string{"setup", "audit", "--json"}, args...)...)
	var report auditReport
	if jsonErr := json.Unmarshal([]byte(out), &report); jsonErr != nil {
		t.Fatalf("stdout is not the report (%v): %s; command: %v", jsonErr, out, err)
	}
	return report, err
}

func auditOf(r auditReport, check string) []auditFinding {
	var found []auditFinding
	for _, f := range r.Data {
		if f.Check == check {
			found = append(found, f)
		}
	}
	return found
}

func httpOffers(f *auditedInstall, rows ...string) {
	f.answers["GET campaigns"] = auditList(rows...)
}

func TestSetupAuditNamesTheAccountsWhoseLinksPassNothing(t *testing.T) {
	f := auditInstall(t)
	httpOffers(f)
	r, err := runAudit(t)
	if err != nil {
		t.Fatal(err)
	}
	got := auditOf(r, "tokens")
	if len(got) != 1 || got[0].Kind != "ppc_account" || got[0].ID != "7" || !strings.Contains(got[0].About, "Native") ||
		!strings.Contains(got[0].Problem, "2 trackers (1, 2)") || got[0].Clicks == nil || *got[0].Clicks != 900 {
		t.Errorf("tokens = %+v, want account 7 (Native) once, with trackers 1 and 2 and the 900 clicks of the busier campaign", got)
	}
	if !r.Complete || r.Checks["tokens"].LookedAt != 3 {
		t.Errorf("complete = %v, checks = %+v, want a whole audit of 3 links", r.Complete, r.Checks["tokens"])
	}
}

func TestSetupAuditNamesTheTrackersOfNoAccount(t *testing.T) {
	f := auditInstall(t)
	httpOffers(f)
	f.answers["GET trackers"] = auditList(`{"tracker_id":1,"aff_campaign_id":1,"ppc_account_id":0}`, `{"tracker_id":2,"aff_campaign_id":1,"ppc_account_id":null}`)
	r, err := runAudit(t)
	if err != nil {
		t.Fatal(err)
	}
	got := auditOf(r, "tokens")
	if len(got) != 1 || got[0].Kind != "tracker" || got[0].ID != "1" || !reflect.DeepEqual(got[0].IDs, []string{"1", "2"}) || got[0].About != "trackers with no traffic source" {
		t.Errorf("tokens = %+v, want one finding for trackers 1 and 2", got)
	}
}

func TestSetupAuditFoldsAProblemManyLinksShareAndKeepsInformationOut(t *testing.T) {
	f := auditInstall(t)
	httpOffers(f)
	f.answers["GET trackers/1/url"] = auditURL(1, "&c1=shared")
	f.answers["GET trackers/2/url"] = auditURL(2, "&c1=shared")
	f.answers["GET trackers/3/url"] = auditURL(3, "&c1=bad")
	r, err := runAudit(t)
	if err != nil {
		t.Fatal(err)
	}
	got := auditOf(r, "links")
	if len(got) != 2 {
		t.Fatalf("links = %+v, want the broken link and one finding for the two that share a warning", got)
	}
	if got[0].Severity != auditBreaks || got[0].ID != "3" || got[0].IDs != nil || got[0].About != "tracker 3 (Offer)" {
		t.Errorf("first = %+v, want tracker 3 breaking, alone", got[0])
	}
	if got[1].Severity != auditWarns || !reflect.DeepEqual(got[1].IDs, []string{"1", "2"}) || got[1].About != "2 trackers (1, 2)" || *got[1].Clicks != 900 {
		t.Errorf("second = %+v, want trackers 1 and 2 with the larger clicks", got[1])
	}
	if r.Counts[auditBreaks] != 1 || r.Counts[auditWarns] != 1 || r.Checks["links"].Findings != 2 {
		t.Errorf("counts = %v, links = %+v", r.Counts, r.Checks["links"])
	}
}

func TestSetupAuditReadsOffersAsTheRedirectsUseThem(t *testing.T) {
	f := auditInstall(t)
	httpOffers(f,
		auditCampaign(1, "http://ok.example/a", 0, "http://ok.example/unused"),
		auditCampaign(2, "http://ok.example/b", 0),
		auditCampaign(3, "http://ok.example/c?s=[[SubID]]", 1, "http://ok.example/d"),
		auditCampaign(4, "http://ok.example/c?s=[[t202ref]]", 0),
		auditCampaign(5, "", 0))
	r, err := runAudit(t)
	if err != nil {
		t.Fatal(err)
	}
	var got []string
	for _, x := range auditOf(r, "offers") {
		got = append(got, x.Severity+" "+x.ID+" "+strings.Fields(x.Problem)[0])
	}
	// 2 had conversions; 4 sends the id under its other name; 1's second URL is never used.
	if want := []string{"break 5 It", "warn 1 --aff-campaign-url", "warn 3 --aff-campaign-url-2"}; !reflect.DeepEqual(got, want) {
		t.Errorf("offers = %v, want %v", got, want)
	}
	if n := len(auditOf(r, "offer_hosts")); n != 0 {
		t.Errorf("%d hosts reported down, want none", n)
	}
}

func TestSetupAuditTellsADeadHostFromItsOwnConnection(t *testing.T) {
	gone := &net.DNSError{Err: "no such host", Name: "x", IsNotFound: true}
	offline := errors.New("network is unreachable")
	for name, tc := range map[string]struct {
		fails  func(string) error
		down   []string
		status string
		err    bool
	}{
		"one gone":                  {func(h string) error { return map[string]error{"gone.example": gone}[h] }, []string{"2"}, auditChecked, false},
		"one unreachable, one not":  {func(h string) error { return map[string]error{"gone.example": offline}[h] }, []string{"2"}, auditChecked, false},
		"the only name gone":        {func(string) error { return gone }, []string{"1", "2"}, auditChecked, false},
		"nothing answered anything": {func(string) error { return offline }, nil, auditUnread, true},
	} {
		t.Run(name, func(t *testing.T) {
			f := auditInstall(t)
			httpOffers(f, auditCampaign(1, "http://ok.example/a?[[subid]]", 0), auditCampaign(2, "http://gone.example/b", 0), auditCampaign(3, "ftp://x.example/", 0))
			stubAuditHosts(t, tc.fails)
			r, err := runAudit(t)
			if (err != nil) != tc.err {
				t.Fatalf("err = %v", err)
			}
			var down []string
			for _, x := range auditOf(r, "offer_hosts") {
				if x.ID != "3" {
					down = append(down, x.ID)
				}
			}
			slices.Sort(down)
			if !reflect.DeepEqual(down, tc.down) || r.Checks["offer_hosts"].Status != tc.status || r.Complete == tc.err {
				t.Errorf("down = %v, check = %+v, complete = %v", down, r.Checks["offer_hosts"], r.Complete)
			}
			// A URL that is no web address is wrong whatever the connection does.
			if n := len(auditOf(r, "offer_hosts")) - len(down); n != 1 {
				t.Errorf("campaign 3's URL reported %d times, want once", n)
			}
			if tc.err && (exitCodeForError(err) != ExitPartialFailure || !strings.Contains(err.Error(), "offer_hosts") || !strings.Contains(hintFor(err), "--skip-hosts")) {
				t.Errorf("err = %v (exit %d), hint = %q", err, exitCodeForError(err), hintFor(err))
			}
		})
	}
}

func TestSetupAuditFollowsARedirectorAsAVisitorDoes(t *testing.T) {
	rule := func(name string, status int, value string, redirects string) string {
		return fmt.Sprintf(`{"rule_name":%q,"status":%d,"criteria":[{"type":"country","statement":"is","value":%q}],"redirects":[%s]}`, name, status, value, redirects)
	}
	const to = `{"redirect_url":"https://x.example/","weight":100}`
	for name, tc := range map[string]struct {
		def   string
		rules []string
		want  []string
	}{
		"a default and nothing else":           {"https://d.example/", nil, nil},
		"nothing at all":                       {"", nil, []string{"break It has no active rule"}},
		"only a switched-off rule":             {"", []string{rule("off", 0, "ALL", to)}, []string{"break It has no active rule"}},
		"a rule for some and no default":       {"", []string{rule("us", 1, "US", to)}, []string{"break It has no default"}},
		"a rule for everyone and no default":   {"", []string{rule("all", 1, "all", to)}, nil},
		"a rule with nowhere to go":            {"https://d.example/", []string{rule("us", 1, "US", "")}, []string{`warn Rule "us" has nowhere`}},
		"a rule for everyone going nowhere":    {"", []string{rule("all", 1, "ALL", "")}, []string{`warn Rule "all" has nowhere`, "break It has no default"}},
		"a rule after the one for everyone":    {"https://d.example/", []string{rule("all", 1, "ALL", to), rule("us", 1, "US", to)}, []string{`warn Rule "us" is never reached`}},
		"a switched-off rule after everyone's": {"https://d.example/", []string{rule("all", 1, "ALL", to), rule("us", 0, "US", to)}, nil},
	} {
		t.Run(name, func(t *testing.T) {
			f := auditInstall(t)
			httpOffers(f)
			f.answers["GET rotators"] = auditList(`{"id":9,"name":"R"}`)
			f.answers["GET rotators/9"] = fmt.Sprintf(`{"data":{"id":9,"name":"R","default_url":%q,"rules":[%s]}}`, tc.def, strings.Join(tc.rules, ","))
			r, err := runAudit(t)
			if err != nil {
				t.Fatal(err)
			}
			got := auditOf(r, "redirectors")
			var said []string
			for _, x := range got {
				said = append(said, x.Severity+" "+x.Problem)
				if x.ID != "9" || x.About != "redirector 9 (R)" || x.Fix != "p202 rotator get 9" {
					t.Errorf("finding = %+v, want it to name redirector 9", x)
				}
			}
			slices.Sort(said)
			slices.Sort(tc.want)
			if len(said) != len(tc.want) {
				t.Fatalf("said %q, want %q", said, tc.want)
			}
			for i, want := range tc.want {
				if !strings.HasPrefix(said[i], want) {
					t.Errorf("said %q, want %q", said[i], want)
				}
			}
		})
	}
}

func auditPages(f *auditedInstall, status map[int]string) {
	var rows []string
	for id := 4; id < 4+len(status); id++ {
		rows = append(rows, fmt.Sprintf(`{"landing_page_id":%d,"landing_page_nickname":"P%d"}`, id, id))
		f.answers[fmt.Sprintf("POST landing-pages/%d/check", id)] = fmt.Sprintf(`{"data":{"landing_page_id":%d,"status":%q,"message":"m%d"}}`, id, status[id], id)
	}
	f.answers["GET landing-pages"] = auditList(rows...)
}

func TestSetupAuditFetchesOnlyThePagesNoClickProves(t *testing.T) {
	f := auditInstall(t)
	httpOffers(f)
	auditPages(f, map[int]string{4: "absent", 5: "present", 6: "legacy", 7: "absent", 8: "mixed", 9: "error", 10: "wrong_id"})
	r, err := runAudit(t)
	if err != nil {
		t.Fatal(err)
	}
	got := map[string]string{}
	for _, x := range auditOf(r, "landing_pages") {
		got[x.ID] = x.Severity + " " + x.Fix
	}
	want := map[string]string{"7": "break p202 landing-page code 7", "8": "warn p202 landing-page code 8", "9": "warn p202 landing-page check 9", "10": "break p202 landing-page code 10"}
	if !reflect.DeepEqual(got, want) {
		t.Errorf("landing pages = %v, want %v", got, want)
	}
	if slices.Contains(f.calls, "POST landing-pages/4/check") {
		t.Error("page 4 recorded clicks and was fetched anyway")
	}
	if c := r.Checks["landing_pages"]; c.LookedAt != 7 || c.Status != auditChecked {
		t.Errorf("landing_pages = %+v, want all 7 looked at", c)
	}
}

func TestSetupAuditSaysWhichPagesItLeft(t *testing.T) {
	status := map[int]string{}
	for id := 4; id < 17; id++ {
		status[id] = "present"
	}
	for name, limited := range map[string]bool{"ours": false, "the server's": true} {
		t.Run(name, func(t *testing.T) {
			f := auditInstall(t)
			httpOffers(f)
			auditPages(f, status)
			left := "5, 6"
			if limited {
				f.status["POST landing-pages/8/check"] = http.StatusTooManyRequests
				left = "8, 7, 6, 5"
			}
			r, err := runAudit(t)
			if err != nil {
				t.Fatal(err)
			}
			c := r.Checks["landing_pages"]
			ids := "(6, 5)"
			if limited {
				ids = "(8, 7, 6, 5)"
			}
			if c.Status != auditPartial || !strings.Contains(c.Reason, ids) || !strings.Contains(c.Reason, "p202 landing-page check") || r.Complete {
				t.Errorf("landing_pages = %+v, complete = %v, want pages %s named as left", c, r.Complete, left)
			}
		})
	}
}

func TestSetupAuditReportsWhatTheTrackingCheckWarnsOf(t *testing.T) {
	f := auditInstall(t)
	httpOffers(f)
	f.answers["GET setup/tracking-check"] = `{"data":{"status":"broken","checks":[{"id":"cron","status":"warning","message":"late"},{"id":"test","status":"failed","message":"HTTP 500"},
		{"id":"postback","status":"warning","message":"refused"},{"id":"click","status":"waiting","message":"none"}]}}`
	r, err := runAudit(t)
	if err != nil {
		t.Fatal(err)
	}
	var got []string
	for _, x := range auditOf(r, "tracking") {
		got = append(got, x.Severity+" "+x.ID+" "+x.Problem+" "+x.Fix)
		if x.Clicks != nil {
			t.Errorf("%s has clicks", x.ID)
		}
	}
	want := []string{"break test HTTP 500 p202 setup check", "warn cron late p202 setup health", "warn postback refused p202 conversion inbound-log --outcome refused"}
	if !reflect.DeepEqual(got, want) {
		t.Errorf("tracking = %q, want %q", got, want)
	}
}

func TestSetupAuditNamesAPartItMayNotReadAndGoesOn(t *testing.T) {
	for call, checks := range map[string][]string{
		"GET trackers":                   {"links", "tokens"},
		"POST trackers/check-links":      {"links", "tokens"},
		"GET rotators":                   {"redirectors"},
		"GET landing-pages":              {"landing_pages"},
		"GET campaigns":                  {"offers", "offer_hosts"},
		"GET setup/tracking-check":       {"tracking"},
		"GET reports/breakdown campaign": {"traffic"},
	} {
		t.Run(call, func(t *testing.T) {
			f := auditInstall(t)
			f.status[call] = http.StatusForbidden
			r, err := runAudit(t)
			if err == nil || exitCodeForError(err) != ExitPartialFailure || hintFor(err) == "" {
				t.Fatalf("err = %v (exit %d), want a partial failure with a hint", err, exitCodeForError(err))
			}
			for name, c := range r.Checks {
				if want := slices.Contains(checks, name); (c.Status == auditUnread) != want || want == (c.Reason == "") {
					t.Errorf("%s = %+v, want unread: %v", name, c, want)
				}
				if slices.Contains(checks, name) && !strings.Contains(err.Error(), name) {
					t.Errorf("err %q does not name %s", err, name)
				}
			}
			if r.Complete {
				t.Error("the audit calls itself complete")
			}
		})
	}
}

func TestSetupAuditIsPartialWhenOneRecordCannotBeRead(t *testing.T) {
	f := auditInstall(t)
	f.answers["GET rotators"] = auditList(`{"id":9,"name":"R"}`)
	f.status["GET rotators/9"] = http.StatusInternalServerError
	f.status["GET trackers/2/url"] = http.StatusInternalServerError
	r, err := runAudit(t)
	if err != nil {
		t.Fatal(err)
	}
	for _, name := range []string{"links", "tokens", "redirectors"} {
		if c := r.Checks[name]; c.Status != auditPartial || c.Reason == "" {
			t.Errorf("%s = %+v, want partial", name, c)
		}
	}
	if r.Complete || r.Checks["links"].LookedAt != 2 {
		t.Errorf("complete = %v, links = %+v", r.Complete, r.Checks["links"])
	}

	// Two redirectors unread are one partial check, with the first one's reason.
	f.answers["GET rotators"] = auditList(`{"id":9,"name":"R"}`, `{"id":10,"name":"S"}`)
	f.status["GET rotators/10"] = http.StatusForbidden
	// None of the links that were read could be checked: that is no check at all.
	f.status["POST trackers/check-links"] = http.StatusForbidden
	r, err = runAudit(t)
	if err == nil || r.Checks["links"].Status != auditUnread || !strings.Contains(r.Checks["redirectors"].Reason, "redirector 9 ") {
		t.Errorf("err = %v, links = %+v, redirectors = %+v", err, r.Checks["links"], r.Checks["redirectors"])
	}
}

func TestSetupAuditFailsWithoutAKeyTheServerTakes(t *testing.T) {
	for _, call := range []string{"GET reports/breakdown campaign", "GET trackers", "GET trackers/2/url", "GET campaigns", "GET setup/tracking-check"} {
		f := auditInstall(t)
		f.status[call] = http.StatusUnauthorized
		out, _, err := executeCommand("setup", "audit", "--json")
		if err == nil || exitCodeForError(err) != ExitAuth || out != "" {
			t.Errorf("%s: err = %v (exit %d), stdout %q, want exit %d and nothing printed", call, err, exitCodeForError(err), out, ExitAuth)
		}
	}
}

func TestSetupAuditNamesATrackerWithNoLink(t *testing.T) {
	f := auditInstall(t)
	httpOffers(f)
	f.answers["GET trackers/2/url"] = `{"data":{"tracker_id":2,"direct_url":" ","tracking_params":""}}`
	r, err := runAudit(t)
	if err != nil {
		t.Fatal(err)
	}
	if got := auditOf(r, "links"); len(got) != 1 || got[0].Severity != auditBreaks || got[0].ID != "2" || r.Checks["links"].LookedAt != 3 {
		t.Errorf("links = %+v, check = %+v, want tracker 2 breaking and all 3 looked at", got, r.Checks["links"])
	}
}

func TestSetupAuditSaysWhenItDoesNotKnowEveryRowsClicks(t *testing.T) {
	var rows []string
	for id := 1; id <= breakdownPageSize; id++ {
		rows = append(rows, fmt.Sprintf(`{"id":%d,"total_clicks":1,"total_leads":0}`, id))
	}
	page := 0
	install := auditInstall(t)
	install.each = func(r *http.Request) (string, bool) {
		q := r.URL.Query()
		if q.Get("breakdown") != "campaign" {
			return "", false
		}
		if q.Get("period") != "last7" {
			t.Errorf("clicks asked for with %s", r.URL.RawQuery)
		}
		page++
		body := strings.Join(rows, ",")
		body = strings.ReplaceAll(body, `"id":`, fmt.Sprintf(`"id":%d`, page))
		return fmt.Sprintf(`{"data":[%s],"truncated":true}`, body), true
	}
	r, err := runAudit(t, "--skip-hosts")
	if err != nil {
		t.Fatal(err)
	}
	if c := r.Checks["traffic"]; c.Status != auditPartial || !strings.Contains(c.Reason, "campaign") || r.Complete {
		t.Errorf("traffic = %+v, complete = %v", c, r.Complete)
	}
	for _, x := range r.Data {
		if x.Clicks != nil {
			t.Errorf("%+v carries clicks from a list that was cut", x)
		}
	}
}

func TestSetupAuditRefusesAnAnswerAboutOtherLinks(t *testing.T) {
	f := auditInstall(t)
	f.answers["POST trackers/check-links"] = `{"data":{"links":[{"link":"https://other.example/","kind":"url","status":"ok","issues":[]}],"total":1}}`
	out, _, err := executeCommand("setup", "audit", "--json")
	if err == nil || exitCodeForError(err) != ExitServer || out != "" || !strings.Contains(hintFor(err), "tracker check-links") {
		t.Errorf("err = %v (exit %d), hint = %q, stdout %q", err, exitCodeForError(err), hintFor(err), out)
	}
}

// The install refuses the CLI as a whole: seven unread checks would hide the one thing to do.
func TestSetupAuditStopsWhenTheInstallRefusesTheCLI(t *testing.T) {
	f := auditInstall(t)
	f.status["GET trackers"] = http.StatusPaymentRequired
	out, _, err := executeCommand("setup", "audit", "--json")
	if err == nil || exitCodeForError(err) != ExitLicence || out != "" || slices.Contains(f.calls, "GET rotators") {
		t.Errorf("err = %v (exit %d), stdout %q, calls %v", err, exitCodeForError(err), out, f.calls)
	}
}

func TestSetupAuditLeavesOutWhatItIsToldTo(t *testing.T) {
	f := auditInstall(t)
	auditPages(f, map[int]string{4: "present", 5: "absent"})
	stubAuditHosts(t, func(host string) error { t.Errorf("%s was looked up", host); return nil })
	r, err := runAudit(t, "--skip-hosts", "--skip-pages")
	if err != nil {
		t.Fatal(err)
	}
	for name, flag := range map[string]string{"offer_hosts": "--skip-hosts", "landing_pages": "--skip-pages"} {
		if c := r.Checks[name]; c.Status != auditSkipped || !strings.Contains(c.Reason, flag) {
			t.Errorf("%s = %+v, want skipped by %s", name, c, flag)
		}
	}
	if r.Complete || slices.Contains(f.calls, "POST landing-pages/5/check") {
		t.Errorf("complete = %v, calls = %v", r.Complete, f.calls)
	}
}

func TestSetupAuditChecksManyLinksInTheServersBatches(t *testing.T) {
	links := make([]auditLink, 2*trackingLinkMax+1)
	for i := range links {
		links[i] = auditLink{id: strconv.Itoa(i), url: "https://t.example/"}
	}
	sizes := func(batches [][]auditLink) (out []int) {
		for _, b := range batches {
			out = append(out, len(b))
		}
		return out
	}
	if got := sizes(auditLinkBatches(links)); !reflect.DeepEqual(got, []int{300, 300, 1}) {
		t.Errorf("batches = %v", got)
	}
	long := strings.Repeat("\u0001", 8000) // six bytes each in JSON
	for i := range links[:60] {
		links[i].url = long
	}
	batches := auditLinkBatches(links[:60])
	total := 0
	for _, b := range batches {
		urls := make([]string, len(b))
		for i, l := range b {
			urls[i] = l.url
		}
		body, err := json.Marshal(map[string]interface{}{"links": urls})
		if err != nil {
			t.Fatal(err)
		}
		if len(body) > trackingLinkRequestMaxBytes {
			t.Errorf("a batch of %d is %d bytes", len(b), len(body))
		}
		total += len(b)
	}
	if total != 60 || len(batches) < 2 {
		t.Errorf("%d links in %d batches", total, len(batches))
	}
}

func TestSetupAuditSaysItInPlainText(t *testing.T) {
	f := auditInstall(t)
	httpOffers(f, auditCampaign(1, "http://ok.example/a", 0), auditCampaign(3, "", 0))
	out, _, err := executeCommand("setup", "audit")
	if err != nil {
		t.Fatal(err)
	}
	broken, warned := strings.Index(out, "BREAK campaign 3 (C3)\n"), strings.Index(out, "WARN  campaign 1 (C1) [50 clicks in 7 days]")
	if broken < 0 || warned < broken || !strings.Contains(out, "Next: p202 campaign update 1") || !strings.Contains(out, "1 break, 2 warn.") {
		t.Errorf("output = %s", out)
	}
	for _, name := range auditChecks {
		if !strings.Contains(out, "\n"+name) {
			t.Errorf("output does not say what became of %s", name)
		}
	}
	if out, errOut, err := executeCommand("setup", "audit", "--table", "--skip-hosts"); err != nil || !strings.Contains(out, "campaign 3 (C3)") || !strings.Contains(errOut, "offer_hosts (skipped)") {
		t.Errorf("--table: %v, stdout %s, stderr %s", err, out, errOut)
	}
}

func TestSetupAuditRefusesATimeoutOfNothing(t *testing.T) {
	f := auditInstall(t)
	_, _, err := executeCommand("setup", "audit", "--timeout", "0s")
	if err == nil || exitCodeForError(err) != ExitValidation || !strings.Contains(hintFor(err), "--timeout 5s") || len(f.calls) != 0 {
		t.Errorf("err = %v, hint = %q, calls = %v", err, hintFor(err), f.calls)
	}
}
