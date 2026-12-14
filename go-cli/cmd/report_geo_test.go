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

// --compare previous asks for the window before; the table keeps previous_class and the test budget, and the
// note says how many locations moved and what the spend on losers would likely have bought at the winners' pace.
func TestReportGeoComparesAndPricesTheMove(t *testing.T) {
	body := strings.Replace(geoBody, `"sale_value":null},
 {"id":21`, `"sale_value":null,"stop_at":null,"call_at":null,"call_toward":null,"previous_class":"keep"},
 {"id":21`, 1)
	body = strings.Replace(body, `"share_of_spend":0.1709,"sale_value":null}]`, `"share_of_spend":0.1709,"sale_value":null,"stop_at":null,"call_at":null,"call_toward":null,"previous_class":"exclude"},
 {"id":30,"name":"Canada","country_code":"CA","country_name":null,"location":"Canada","total_clicks":100,"total_cost":60,"total_leads":1,"total_income":50,"cpa":60,"epc":0.5,
  "class":"keep","bid_adjustment":0,"chance_beats_target":0.31,"estimate":27.1,"estimate_low":20.2,"estimate_high":36.3,"seen":60,"performance":0.92,"spend_not_earning":4.6,"share_of_spend":0.01,"sale_value":null,"stop_at":112.4,"call_at":340.1,"call_toward":"pull","previous_class":null}]`, 1)
	body = strings.Replace(body, `"scale_cost":4200,"scale_sales":210}`, `"scale_cost":4200,"scale_sales":210,
  "move_to_scale":{"spend":2840,"sales":66,"income":null,"likely_sales":141.3,"likely_sales_low":129.8,"likely_sales_high":153.2,"likely_income":null,"likely_income_low":null,"likely_income_high":null}}`, 1)
	body = strings.Replace(body, `"currency":"USD"`, `"window":{"time_from":1,"time_to":2},"previous":{"time_from":0,"time_to":0,"judged":true,"not_judged_because":null,"classes":null},"currency":"USD"`, 1)
	if !strings.Contains(body, `"move_to_scale"`) || !strings.Contains(body, `"Canada"`) || !strings.Contains(body, `"previous":{`) {
		t.Fatal("the test body was not built")
	}
	requests := geoServer(t, true, geoAnswers(body))
	stdout, stderr, err := executeCommand("report", "geo", "--compare", "PREVIOUS", "--table")
	if err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	if q := requests()[0].query; q.Get("compare") != "previous" {
		t.Errorf("compare = %q, want previous", q.Get("compare"))
	}
	for _, want := range []string{"previous_class", "call_at", "stop_at", "112.4", "340.1"} {
		if !strings.Contains(stdout, want) {
			t.Errorf("table lacks %q:\n%s", want, stdout)
		}
	}
	for _, want := range []string{
		"The $2840.00 on pull and exclude locations bought 66 sale(s); at the winners' pace it would likely have bought 141 (130 to 153).",
		"1 location(s) changed class since the window before.",
	} {
		if !strings.Contains(stderr, want) {
			t.Errorf("stderr = %q, want it to contain %q", stderr, want)
		}
	}
}

// A window before that was not judged says why, and no class is said to have changed.
func TestReportGeoSaysWhyTheWindowBeforeWasNotJudged(t *testing.T) {
	body := strings.Replace(geoBody, `"currency":"USD"`, `"window":{"time_from":1,"time_to":2},"previous":{"time_from":0,"time_to":0,"judged":false,"not_judged_because":"roas needs income, and these locations have none in this window: use cpa.","classes":null},"currency":"USD"`, 1)
	if !strings.Contains(body, `"judged":false,"not_judged_because":"roas needs`) {
		t.Fatal("the test body was not built")
	}
	geoServer(t, true, geoAnswers(body))
	_, stderr, err := executeCommand("report", "geo", "--compare", "previous", "--table")
	if err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	if want := "The window before was not judged: roas needs income, and these locations have none in this window: use cpa."; !strings.Contains(stderr, want) {
		t.Errorf("stderr = %q, want it to contain %q", stderr, want)
	}
	if strings.Contains(stderr, "changed class") {
		t.Errorf("stderr = %q, says a class changed against a window that was not judged", stderr)
	}
}

// Under roas the likely income counts income still to come, so the note names it beside what was earned.
func TestReportGeoRoasMoveNamesIncomeStillToCome(t *testing.T) {
	body := strings.Replace(geoBody, `"metric":"cpa"`, `"metric":"roas"`, 1)
	body = strings.Replace(body, `"scale_cost":4200,"scale_sales":210}`, `"scale_cost":4200,"scale_sales":210,
  "move_to_scale":{"spend":12000,"sales":18,"sales_to_come":105.7,"income":900,"income_to_come":5282.84,"likely_sales":359.3,"likely_sales_low":348.6,"likely_sales_high":370.2,"likely_income":17966.9,"likely_income_low":17428.1,"likely_income_high":18510}}`, 1)
	if !strings.Contains(body, `"metric":"roas"`) || !strings.Contains(body, `"income_to_come":5282.84`) {
		t.Fatal("the test body was not built")
	}
	for _, c := range []struct{ toCome, want string }{
		{"5282.84", "earned $900.00 (about $5282.84 more still to come); at the winners' pace it would likely have earned $17966.90 ($17428.10 to $18510.00)."},
		{"0.49", "earned $900.00; at the winners' pace"},
		{"null", "earned $900.00; at the winners' pace"},
	} {
		geoServer(t, true, geoAnswers(strings.Replace(body, `"income_to_come":5282.84`, `"income_to_come":`+c.toCome, 1)))
		_, stderr, err := executeCommand("report", "geo", "--metric", "roas", "--table")
		if err != nil {
			t.Fatalf("%v (stderr %q)", err, stderr)
		}
		if !strings.Contains(stderr, "The $12000.00 on pull and exclude locations "+c.want) {
			t.Errorf("income_to_come %s: stderr = %q, want it to contain %q", c.toCome, stderr, c.want)
		}
	}
}

// The note says what the figures rest on when it is worth weighing: recent cost, a set CPC, cost recorded only on
// sales, an old GeoIP database and an unlisted proxy, each in the server's own words where the server words it;
// kept sales and sales still to come are table columns.
func TestReportGeoSaysWhatTheFiguresRestOn(t *testing.T) {
	body := strings.Replace(geoBody, `"total_leads":210,`, `"total_leads":210,"refunded_sales":4,"kept_sales":206,"arrived":0.8125,"sales_to_come":12.37,`, 1)
	body = strings.Replace(body, `"prior_sales":4.234011}`, `"prior_sales":4.234011,"arrived":0.874}`, 1)
	body = strings.Replace(body, `"scale_cost":4200,"scale_sales":210}`, `"scale_cost":4200,"scale_sales":210,
  "move_to_scale":{"spend":2840,"sales":66,"sales_to_come":3.6,"income":null,"income_to_come":null,"likely_sales":141.3,"likely_sales_low":129.8,"likely_sales_high":153.2,"likely_income":null,"likely_income_low":null,"likely_income_high":null}}`, 1)
	body = strings.Replace(body, `"exports":`, `"cost_basis":{"ledger_share":0,"flat_cpc_share":0.2104,"on_sales_share":0.0712,
  "flat_cpc_accounts":[{"id":7,"name":"Search","cpc":0.5,"cost":1200},{"id":9,"name":null,"cpc":1.25,"cost":20}],"on_sales_accounts":[{"id":8,"name":"CPA deal","cost":406}]},
 "late_sales":{"as_of":1,"horizon_days":30,"history_days":90,"curve_basis":"measured","sales_measured":420,"arrived_by":[{"days":1,"share":0.4}]},
 "placement":{"geoip":{"state":"stale","built_at":1,"built_on":"2018-01-02","age_days":3258,"stale_after_days":30,"warning":"The GeoIP database was built on 2018-01-02."},
  "proxy_warning":"Some visits arrive through a proxy that P202_TRUSTED_PROXIES does not list."},
 "exports":`, 1)
	if !strings.Contains(body, `"placement"`) || !strings.Contains(body, `"kept_sales":206`) || !strings.Contains(body, `"sales_to_come":3.6`) || !strings.Contains(body, `"arrived":0.874`) {
		t.Fatal("the test body was not built")
	}
	geoServer(t, true, geoAnswers(body))
	stdout, stderr, err := executeCommand("report", "geo", "--table")
	if err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	for _, want := range []string{"kept_sales", "206", "sales_to_come", "12.37"} {
		if !strings.Contains(stdout, want) {
			t.Errorf("table lacks %q:\n%s", want, stdout)
		}
	}
	for _, want := range []string{
		"bought 66 sale(s) (about 4 more still to come); at the winners' pace",
		"Only 87% of the cost has had time to bring its sales in; each location counts only that part.",
		"21% of the cost is one set CPC on every click (Search at $0.50, account 9 at $1.25), a price set in Prosper202 rather than what was paid.",
		"7% of the cost is recorded only on clicks with a sale, so those locations pay only when they sell.",
		"The GeoIP database was built on 2018-01-02.",
		"Some visits arrive through a proxy that P202_TRUSTED_PROXIES does not list.",
	} {
		if !strings.Contains(stderr, want) {
			t.Errorf("stderr = %q, want it to contain %q", stderr, want)
		}
	}

	// All in and every price from the ledger: nothing to add.
	plain := strings.Replace(body, `"arrived":0.874}`, `"arrived":1}`, 1)
	plain = strings.Replace(plain, `"flat_cpc_share":0.2104,"on_sales_share":0.0712`, `"flat_cpc_share":0.01,"on_sales_share":0`, 1)
	plain = strings.Replace(plain, `"warning":"The GeoIP database was built on 2018-01-02."},
  "proxy_warning":"Some visits arrive through a proxy that P202_TRUSTED_PROXIES does not list."}`, `"warning":null},"proxy_warning":null}`, 1)
	if plain == body || strings.Contains(plain, "2018-01-02.") || strings.Contains(plain, `"on_sales_share":0.0712`) {
		t.Fatal("the plain body was not built")
	}
	geoServer(t, true, geoAnswers(plain))
	_, stderr, err = executeCommand("report", "geo", "--table")
	if err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	for _, not := range []string{"had time", "set CPC", "only on clicks with a sale", "GeoIP database", "proxy"} {
		if strings.Contains(stderr, not) {
			t.Errorf("stderr = %q, want no %q", stderr, not)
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

// Figures pooled over several traffic source accounts come with no lists, and the reason is said instead.
func TestReportGeoSaysWhyNoListsWereGiven(t *testing.T) {
	why := "These figures pool the cost of 2 traffic source accounts, so a list pasted into one would carry the others' results: filter to one traffic source account for its lists."
	body := strings.Replace(geoBody, `"exports":{"google_ads":"Location\tBid adjustment\nUnited States\t+25%","microsoft_ads":"Location\tBid Adjustment\nUnited States\t25",
  "exclusions":"United Kingdom","budget_moves":null}`, `"exports":{"google_ads":null,"microsoft_ads":null,"exclusions":null,"budget_moves":null},"exports_withheld_because":"`+why+`"`, 1)
	if body == geoBody {
		t.Fatal("the fixture's exports were not replaced")
	}
	geoServer(t, true, geoAnswers(body))
	stdout, stderr, err := executeCommand("report", "geo", "--export", "all")
	if err != nil {
		t.Fatal(err)
	}
	if stdout != "" || !strings.Contains(stderr, "No lists: "+why) {
		t.Errorf("export: stdout %q, stderr %q", stdout, stderr)
	}
	geoServer(t, true, geoAnswers(body))
	_, stderr, err = executeCommand("report", "geo", "--table")
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(stderr, "No lists to paste: "+why) || strings.Contains(stderr, "add --export") {
		t.Errorf("table note: %q", stderr)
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
		{[]string{"--compare", "last"}, "compare"},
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

// --compare with no window is the server's 422 on compare; the hint names the flags that give it one.
func TestReportGeoCompareWithNoWindowSaysWhichFlagsGiveOne(t *testing.T) {
	geoServer(t, true, func(string, url.Values) (int, string) {
		return 422, `{"error":true,"message":"Invalid compare","status":422,"code":"validation_failed","field_errors":{"compare":"Needs a window with both ends: a period, or time_from and time_to"}}`
	})
	_, _, err := executeCommand("report", "geo", "--compare", "previous")
	if err == nil {
		t.Fatal("a 422 must fail the command")
	}
	if got := exitCodeForError(err); got != ExitValidation {
		t.Errorf("exit code %d, want %d (validation)", got, ExitValidation)
	}
	if hint := hintFor(err); !strings.Contains(hint, "--period") || !strings.Contains(hint, "--time-from") {
		t.Errorf("hint %q must name --period and --time-from", hint)
	}
}
