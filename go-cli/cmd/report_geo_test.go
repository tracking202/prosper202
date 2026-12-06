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

// geoServer advertises the geo report (or not) and answers every other request with respond, recording each
// request's path and query.
func geoServer(t *testing.T, advertise bool, respond func(path string, q url.Values) (int, string)) func() []recordedRequest {
	t.Helper()
	var mu sync.Mutex
	var got []recordedRequest
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch {
		case strings.HasSuffix(r.URL.Path, "/capabilities"):
			features := `"staged_writes":true`
			if advertise {
				features += `,"report_geo":true`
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
		status, body := respond(r.URL.Path, r.URL.Query())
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

const geoBody = `{"data":[
 {"id":19,"name":"United States","country_code":"US","country_name":null,"location":"United States","total_clicks":8400,"total_cost":4200,"total_leads":210,"total_income":10500,"cpa":20,"epc":1.25,
  "class":"scale","bid_adjustment":0.25,"chance_beats_target":0.9986,"estimate":20.0966,"estimate_low":18.4627,"estimate_high":21.9995,"seen":20,"performance":1.2383,"spend_not_earning":0,"share_of_spend":0.5497,"sale_value":null},
 {"id":21,"name":"United Kingdom","country_code":"GB","country_name":null,"location":"United Kingdom","total_clicks":2600,"total_cost":1300,"total_leads":18,"total_income":900,"cpa":72.22,"epc":0.35,
  "class":"exclude","bid_adjustment":0,"chance_beats_target":0,"estimate":63.208,"estimate_low":49.3971,"estimate_high":85.4562,"seen":72.2222,"performance":0.3937,"spend_not_earning":788.17,"share_of_spend":0.1709,"sale_value":null}],
 "level":"country","available_levels":["country","region","city"],"judged":true,"not_judged_because":null,
 "model":{"max_increase":50,"metric":"cpa","target":24.885993,"target_set":false,"prior_sales":4.234011},
 "totals":{"classes":{"scale":{"locations":1,"cost":4200,"sales":210},"keep":{"locations":0,"cost":0,"sales":0},"early":{"locations":0,"cost":0,"sales":0},
   "pull":{"locations":2,"cost":1540,"sales":48},"exclude":{"locations":1,"cost":1300,"sales":18}},
  "pull_and_exclude_cost":2840,"pull_and_exclude_not_earning":1084.6,"scale_cost":4200,"scale_sales":210},
 "unplaced":{"locations":1,"total_clicks":10,"total_cost":50,"total_leads":1,"total_income":50},
 "exports":{"google_ads":"Location\tBid adjustment\nUnited States\t+25%","microsoft_ads":"Location\tBid Adjustment\nUnited States\t25",
  "exclusions":"United Kingdom","budget_moves":null},
 "currency":"USD","other_currencies":[]}`

func geoAnswers(body string) func(string, url.Values) (int, string) {
	return func(string, url.Values) (int, string) { return 200, body }
}

// Every flag reaches the query as the server names it, and --json passes the answer on as the server sent it.
func TestReportGeoSendsItsFlagsAndPassesTheAnswerOn(t *testing.T) {
	requests := geoServer(t, true, geoAnswers(geoBody))
	stdout, stderr, err := executeCommand("report", "geo", "--level", "REGION", "--metric", "roas", "--target", "2.5",
		"--max-increase", "100", "--period", "last30", "--aff-campaign-id", "7", "--json")
	if err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	reqs := requests()
	if len(reqs) != 1 || reqs[0].path != "reports/geo" {
		t.Fatalf("want one GET reports/geo, got %v", reqs)
	}
	q := reqs[0].query
	want := map[string]string{"level": "region", "metric": "roas", "target": "2.5", "max_increase": "100", "period": "last30", "aff_campaign_id": "7"}
	for k, v := range want {
		if q.Get(k) != v {
			t.Errorf("query %s = %q, want %q (%v)", k, q.Get(k), v, q)
		}
	}
	var answer map[string]interface{}
	if err := json.Unmarshal([]byte(stdout), &answer); err != nil {
		t.Fatalf("--json prints the answer: %v\n%s", err, stdout)
	}
	if answer["exports"] == nil || answer["model"] == nil || stderr != "" {
		t.Errorf("--json keeps the whole answer and stderr empty; stderr %q, %s", stderr, stdout)
	}
}

// With no flags the request asks the defaults by name, and leaves the target and cap to the server.
func TestReportGeoDefaults(t *testing.T) {
	requests := geoServer(t, true, geoAnswers(geoBody))
	if _, stderr, err := executeCommand("report", "geo", "--json"); err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	q := requests()[0].query
	if q.Get("level") != "country" || q.Get("metric") != "cpa" || q.Has("target") || q.Has("max_increase") {
		t.Errorf("defaults: %v", q)
	}
}

// A table keeps the columns that judge a location, and one note under it gives the target, what to scale and pull,
// what was not placed, and how to get the lists.
func TestReportGeoTableSaysWhatToDo(t *testing.T) {
	geoServer(t, true, geoAnswers(geoBody))
	stdout, stderr, err := executeCommand("report", "geo", "--table")
	if err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	if !strings.Contains(stdout, "United Kingdom") || strings.Contains(stdout, "share_of_spend") || strings.Contains(strings.ToLower(stdout), "epc") {
		t.Errorf("table: the judging columns only:\n%s", stdout)
	}
	for _, want := range []string{
		"Target: $24.89 per sale (the account's own). Scale 1 location(s) ($4200.00 spend); pull or exclude 3 ($2840.00 spend, $1084.60 of it not earning).",
		"Lists to paste: add --export",
		"Traffic GeoIP could not place (10 clicks, $50.00 spend) is not judged.",
	} {
		if !strings.Contains(stderr, want) {
			t.Errorf("stderr = %q, want it to contain %q", stderr, want)
		}
	}
}

// --export prints one list bare, ready to paste; all prints each under its title; an empty one says so on stderr.
func TestReportGeoExportPrintsTheLists(t *testing.T) {
	geoServer(t, true, geoAnswers(geoBody))
	stdout, stderr, err := executeCommand("report", "geo", "--export", "google-ads")
	if err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	if stdout != "Location\tBid adjustment\nUnited States\t+25%\n" {
		t.Errorf("google-ads: %q", stdout)
	}

	geoServer(t, true, geoAnswers(geoBody))
	stdout, _, err = executeCommand("report", "geo", "--export", "all")
	if err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"== Google Ads location bid adjustments\n", "== Microsoft Advertising location bid adjustments\n", "== Locations to exclude\nUnited Kingdom\n"} {
		if !strings.Contains(stdout, want) {
			t.Errorf("all: want %q in\n%s", want, stdout)
		}
	}
	if strings.Contains(stdout, "Budget moves") {
		t.Errorf("an empty list is left out of all:\n%s", stdout)
	}

	geoServer(t, true, geoAnswers(geoBody))
	stdout, stderr, err = executeCommand("report", "geo", "--export", "budget-moves")
	if err != nil {
		t.Fatal(err)
	}
	if stdout != "" || !strings.Contains(stderr, "Nothing for Budget moves") {
		t.Errorf("empty list: stdout %q, stderr %q", stdout, stderr)
	}
}

// An account with nothing to judge lists its locations and says why under the table.
func TestReportGeoNotJudgedSaysWhy(t *testing.T) {
	body := `{"data":[{"id":1,"location":"Canada","class":null,"total_cost":10,"total_leads":0}],"level":"country","available_levels":["country"],
 "judged":false,"not_judged_because":"No sales in this window to judge a location against","model":null,"totals":null,
 "unplaced":{"locations":0,"total_clicks":0,"total_cost":0,"total_leads":0,"total_income":0},
 "exports":{"google_ads":null,"microsoft_ads":null,"exclusions":null,"budget_moves":null},"currency":"USD"}`
	geoServer(t, true, geoAnswers(body))
	_, stderr, err := executeCommand("report", "geo", "--table")
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(stderr, "Not judged: No sales in this window") {
		t.Errorf("stderr = %q", stderr)
	}
}

// What the server would refuse is refused before any request, naming the flag.
func TestReportGeoRefusesWhatItCannotRead(t *testing.T) {
	cases := []struct {
		args []string
		says string
	}{
		{[]string{"--target", "abc"}, "--target"},
		{[]string{"--target", "0"}, "--target"},
		{[]string{"--target", "0.000"}, "--target"},
		{[]string{"--target", "$25"}, "--target"},
		{[]string{"--target", "1.1234567"}, "--target"},
		{[]string{"--max-increase", "5"}, "--max-increase"},
		{[]string{"--max-increase", "301"}, "--max-increase"},
		{[]string{"--max-increase", "50.5"}, "--max-increase"},
		{[]string{"--max-increase", "-20"}, "--max-increase"},
		{[]string{"--level", "zip"}, "level"},
		{[]string{"--metric", "cpc"}, "metric"},
		{[]string{"--export", "facebook"}, "export"},
	}
	for _, c := range cases {
		t.Run(strings.Join(c.args, " "), func(t *testing.T) {
			requests := geoServer(t, true, geoAnswers(geoBody))
			stdout, _, err := executeCommand(append([]string{"report", "geo", "--json"}, c.args...)...)
			if err == nil {
				t.Fatalf("want a refusal, got none: %s", stdout)
			}
			if code := exitCodeForError(err); code != ExitValidation {
				t.Errorf("exit code %d, want %d (validation): %v", code, ExitValidation, err)
			}
			if !strings.Contains(err.Error(), c.says) {
				t.Errorf("the refusal names %s: %v", c.says, err)
			}
			if n := len(requests()); n != 0 {
				t.Errorf("refused before any request, got %d", n)
			}
			if stdout != "" {
				t.Errorf("stdout stays empty on failure: %q", stdout)
			}
		})
	}
}

// A server from before the geo report answers 404: the hint names the upgrade and the command that works there.
func TestReportGeoOnAServerWithoutIt(t *testing.T) {
	geoServer(t, false, func(string, url.Values) (int, string) {
		return 404, `{"error":{"message":"Not found"}}`
	})
	_, _, err := executeCommand("report", "geo", "--json")
	if err == nil {
		t.Fatal("want an error")
	}
	if h := hintFor(err); !strings.Contains(h, "1.9.81") || !strings.Contains(h, "report breakdown --breakdown country") {
		t.Errorf("hint = %q", h)
	}
}

func TestReportGeoUsesAccountCurrency(t *testing.T) {
	geoServer(t, true, geoAnswers(strings.Replace(geoBody, `"currency":"USD"`, `"currency":"EUR"`, 1)))
	_, stderr, err := executeCommand("report", "geo", "--table")
	if err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"24.89 EUR per sale", "4200.00 EUR spend", "2840.00 EUR spend", "1084.60 EUR of it", "50.00 EUR spend"} {
		if !strings.Contains(stderr, want) {
			t.Errorf("stderr = %q, want it to contain %q", stderr, want)
		}
	}
}
