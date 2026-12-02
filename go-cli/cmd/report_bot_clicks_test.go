package cmd

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync"
	"testing"
)

// botClicksServer advertises the bot click report (or not) and answers every
// other request with status and body, recording each request.
func botClicksServer(t *testing.T, advertise bool, status int, body string) func() []recordedRequest {
	t.Helper()
	var mu sync.Mutex
	var got []recordedRequest
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch {
		case strings.HasSuffix(r.URL.Path, "/capabilities"):
			features := `"staged_writes":true`
			if advertise {
				features += `,"report_bot_clicks":true`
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

// botClicksBody has two flagged addresses (one masked), one flagged
// placement, and the 3 most costly of 3 addresses listed.
const botClicksBody = `{
 "data":[
  {"address":"203.0.113.7","masked":false,"clicks":6,"likely":6,"suspect":0,"cost":12,"likely_cost":12,"conversions":0,"isp":"Hetzner Online GmbH","countries":["DE"],"signals":{"dc":6,"fast":5},"exclude":true},
  {"address":"198.51.100.0","masked":true,"clicks":2,"likely":0,"suspect":2,"cost":2,"likely_cost":0,"conversions":0,"isp":"OVH SAS","countries":["FR"],"signals":{"dc":2},"exclude":false}
 ],
 "placements":[
  {"placement":"games.example","clicks":6,"likely":6,"suspect":0,"cost":12,"likely_cost":12,"conversions":0,"exclude":true}
 ],
 "summary":{"clicks":40,"likely":6,"suspect":2,"likely_cost":12,"suspect_cost":2,"total_cost":60,"cost_known":true,"conversions":3,
  "likely_already_filtered":1,"likely_with_click_id":1,"addresses":20,"flagged_addresses":3,"flagged_placements":1,"masked_clicks":2},
 "signals":[{"signal":"dc","clicks":8}],
 "not_checked":["Landing page activity: no clicks in this window went through a landing page."],
 "exclusions":{"platform":"google","ip_list_total":2,"placements_total":1,"wildcards":[],"ips":["203.0.113.7","2001:db8::9"],"ip_max":500,"over_limit":false,
  "ip_note":"","placements":["games.example"],"placement_note":""},
 "request":{"platform":"google","platform_name":"Google Ads","where":"Google Ads support","what":"an invalid click investigation",
  "text":"Subject: Invalid click investigation request\n\nHello,\n[your name]"},
 "window":{"first_click_day":"2026-06-01","last_click_day":"2026-06-07"},
 "targets":[],"cpc":null,"place_by":"referer","limit":2,"truncated":true,
 "currency":"USD","other_currencies":[],"timezone":"America/New_York"
}`

// Every flag reaches the query as the server names it, and --json passes the
// answer on as the server sent it.
func TestReportBotClicksSendsItsFlagsAndPassesTheAnswerOn(t *testing.T) {
	requests := botClicksServer(t, true, 200, botClicksBody)
	stdout, stderr, err := executeCommand("report", "bot-clicks", "--targets", "us, ca,US", "--cpc", "1.20", "--place-by", "C1",
		"--platform", "Microsoft", "--account", "123-456-7890", "--limit", "20", "--aff-campaign-id", "7", "--period", "last7", "--json")
	if err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	reqs := requests()
	if len(reqs) != 1 || reqs[0].path != "reports/bot-clicks" {
		t.Fatalf("want one GET reports/bot-clicks, got %v", reqs)
	}
	want := map[string]string{"targets": "US,CA", "cpc": "1.20", "place_by": "c1", "platform": "microsoft", "account": "123-456-7890",
		"limit": "20", "aff_campaign_id": "7", "period": "last7"}
	for k, v := range want {
		if reqs[0].query.Get(k) != v {
			t.Errorf("query %s = %q, want %q (%v)", k, reqs[0].query.Get(k), v, reqs[0].query)
		}
	}
	var answer map[string]interface{}
	if err := json.Unmarshal([]byte(stdout), &answer); err != nil {
		t.Fatalf("--json prints the answer: %v\n%s", err, stdout)
	}
	if answer["exclusions"] == nil || answer["request"] == nil || stderr != "" {
		t.Errorf("--json keeps the whole answer and stderr empty; stderr %q", stderr)
	}
}

// The table lists the flagged addresses (or placements), and one note sums
// up the cost, what was left out and what to print next.
func TestReportBotClicksTableListsWhatToLookAt(t *testing.T) {
	requests := botClicksServer(t, true, 200, botClicksBody)
	stdout, stderr, err := executeCommand("report", "bot-clicks", "--table")
	if err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	if q := requests()[0].query; q.Has("targets") || q.Has("cpc") || q.Has("platform") || q.Has("limit") || q.Has("place_by") || q.Has("account") {
		t.Errorf("flags not given are not sent: %v", q)
	}
	lines := strings.Split(strings.TrimRight(stdout, "\n"), "\n")
	if len(lines) != 4 {
		t.Fatalf("a header, a rule and one row per address, got:\n%s", stdout)
	}
	if h := strings.Fields(lines[0]); len(h) < 2 || h[0] != "address" || h[len(h)-1] != "exclude" {
		t.Errorf("columns run from address to exclude: %q", h)
	}
	if !strings.HasPrefix(lines[2], "203.0.113.7") || !strings.Contains(lines[2], "Hetzner") {
		t.Errorf("the costliest address first: %q", lines[2])
	}
	for _, want := range []string{
		"6 of 40 clicks are likely bots ($12.00), 2 suspect ($2.00); 1 of the likely ones were already filtered.",
		"The 2 costliest of 3 addresses are listed; raise --limit for more.",
		"To exclude on Google Ads: 2 address entries, 1 placement;",
		"--print exclusions or placement-exclusions",
		"Not checked: Landing page activity",
	} {
		if !strings.Contains(stderr, want) {
			t.Errorf("stderr lacks %q:\n%s", want, stderr)
		}
	}

	stdout, _, err = executeCommand("report", "bot-clicks", "--table", "--placements")
	if err != nil {
		t.Fatal(err)
	}
	if lines := strings.Split(strings.TrimRight(stdout, "\n"), "\n"); len(lines) != 3 || !strings.HasPrefix(lines[2], "games.example") ||
		!strings.HasPrefix(lines[0], "placement") {
		t.Errorf("--placements lists the placements:\n%s", stdout)
	}
}

// --print writes one text and nothing else, even under --json.
func TestReportBotClicksPrintWritesOneText(t *testing.T) {
	botClicksServer(t, true, 200, botClicksBody)
	for flag, want := range map[string]string{
		"request":              "Subject: Invalid click investigation request\n\nHello,\n[your name]\n",
		"Exclusions":           "203.0.113.7\n2001:db8::9\n",
		"placement-exclusions": "games.example\n",
	} {
		stdout, stderr, err := executeCommand("report", "bot-clicks", "--print", flag, "--json")
		if err != nil {
			t.Fatalf("--print %s: %v (stderr %q)", flag, err, stderr)
		}
		if stdout != want || stderr != "" {
			t.Errorf("--print %s printed %q (stderr %q), want %q", flag, stdout, stderr, want)
		}
	}
}

// A platform with no IP exclusion setting gets the addresses for its records, not as something to exclude.
func TestReportBotClicksSaysWhereNoAddressListIsTaken(t *testing.T) {
	body := strings.Replace(botClicksBody, `"ip_max":500`, `"ip_max":0`, 1)
	body = strings.Replace(body, `"platform_name":"Google Ads"`, `"platform_name":"Meta Ads"`, 1)
	if body == botClicksBody || !strings.Contains(body, `"ip_max":0`) || !strings.Contains(body, "Meta Ads") {
		t.Fatal("the fixture did not change")
	}
	botClicksServer(t, true, 200, body)
	_, stderr, err := executeCommand("report", "bot-clicks", "--table")
	if err != nil {
		t.Fatal(err)
	}
	want := "Meta Ads has no IP exclusion setting, so the 2 address entries are for your records and its support; to exclude there: 1 placement;"
	if !strings.Contains(stderr, want) || strings.Contains(stderr, "To exclude on") {
		t.Errorf("stderr lacks %q or still offers the addresses to exclude:\n%s", want, stderr)
	}
}

// Money in another currency carries its code, not a dollar sign.
func TestReportBotClicksNamesTheAccountsCurrency(t *testing.T) {
	botClicksServer(t, true, 200, strings.Replace(botClicksBody, `"currency":"USD"`, `"currency":"EUR"`, 1))
	_, stderr, err := executeCommand("report", "bot-clicks", "--table")
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(stderr, "(12.00 EUR)") || strings.Contains(stderr, "$") {
		t.Errorf("the note names EUR amounts as such:\n%s", stderr)
	}
}

// What the server would refuse is refused before any request, naming the
// flag, with what to do instead.
func TestReportBotClicksRefusesBeforeAsking(t *testing.T) {
	requests := botClicksServer(t, true, 200, botClicksBody)
	for _, c := range []struct {
		args []string
		msg  string
		hint string
	}{
		{[]string{"--targets", "USA"}, `"USA" is not a two-letter country code`, "--targets US,CA,GB"},
		{[]string{"--targets", "U1"}, `"U1" is not a two-letter country code`, "--targets US,CA,GB"},
		{[]string{"--targets", "US,,CA"}, "an empty entry between commas", "--targets US,CA,GB"},
		{[]string{"--targets", "US,CA,"}, "an empty entry between commas", "--targets US,CA,GB"},
		{[]string{"--targets", "US CA"}, `"US CA" is not a two-letter country code`, "--targets US,CA,GB"},
		{[]string{"--cpc", "$1"}, `invalid --cpc "$1"`, "no currency sign"},
		{[]string{"--cpc", "0"}, `invalid --cpc "0"`, "--cpc 1.25"},
		{[]string{"--account", " "}, "--account was given an empty value", ""},
		{[]string{"--account", strings.Repeat("x", 65)}, "invalid --account", "123-456-7890"},
		{[]string{"--limit", "0"}, `invalid --limit "0"`, "default 50"},
		{[]string{"--limit", "501"}, `invalid --limit "501"`, "default 50"},
		{[]string{"--limit", "1e2"}, `invalid --limit "1e2"`, "default 50"},
		{[]string{"--platform", "bing"}, "bing", ""},
		{[]string{"--place-by", "c5"}, "c5", ""},
		{[]string{"--print", "csv"}, "csv", ""},
	} {
		_, _, err := executeCommand(append([]string{"report", "bot-clicks"}, c.args...)...)
		if err == nil {
			t.Errorf("%q: want a refusal", c.args)
			continue
		}
		if !strings.Contains(err.Error(), c.msg) {
			t.Errorf("%q: error %q lacks %q", c.args, err.Error(), c.msg)
		}
		if exitCodeForError(err) != ExitValidation {
			t.Errorf("%q: exit %d, want %d", c.args, exitCodeForError(err), ExitValidation)
		}
		if c.hint != "" && !strings.Contains(hintFor(err), c.hint) {
			t.Errorf("%q: hint %q lacks %q", c.args, hintFor(err), c.hint)
		}
	}
	tooMany := make([]string, botClickMaxTargets+1)
	for i := range tooMany {
		tooMany[i] = string(rune('A'+i/26%26)) + string(rune('A'+i%26))
	}
	if _, _, err := executeCommand("report", "bot-clicks", "--targets", strings.Join(tooMany, ",")); err == nil ||
		!strings.Contains(err.Error(), "at most 100") {
		t.Errorf("101 countries are refused: %v", err)
	}
	if n := len(requests()); n != 0 {
		t.Errorf("nothing refused reaches the server, got %d requests", n)
	}
}

// An older server without the report gets the upgrade named; one that has
// it passes its own 404 on.
func TestReportBotClicksNamesTheUpgradeOnAnOlderServer(t *testing.T) {
	botClicksServer(t, false, 404, `{"error":{"message":"Not found"}}`)
	_, _, err := executeCommand("report", "bot-clicks")
	if err == nil || !strings.Contains(hintFor(err), "upgrade Prosper202 to 1.9.81") {
		t.Fatalf("want the upgrade hint, got %v (hint %q)", err, hintFor(err))
	}

	botClicksServer(t, true, 404, `{"error":{"message":"Not found"}}`)
	_, _, err = executeCommand("report", "bot-clicks")
	if err == nil || strings.Contains(hintFor(err), "upgrade Prosper202") {
		t.Errorf("a server that has the report keeps its own answer, got %v (hint %q)", err, hintFor(err))
	}
}

// An answer with no summary is the server's failure, not an empty report.
func TestReportBotClicksRefusesAnAnswerItCannotRead(t *testing.T) {
	botClicksServer(t, true, 200, `{"data":[]}`)
	_, _, err := executeCommand("report", "bot-clicks", "--table")
	if err == nil || exitCodeForError(err) != ExitServer || !strings.Contains(err.Error(), "could not be read") {
		t.Errorf("want a server failure, got %v", err)
	}
}
