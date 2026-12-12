package cmd

import (
	"encoding/json"
	"fmt"
	"net/http"
	"net/http/httptest"
	"net/url"
	"strconv"
	"strings"
	"sync"
	"testing"
)

// wasteServer advertises the waste report (or not) and answers every other
// request with respond, recording each request's path and query.
func wasteServer(t *testing.T, advertise bool, respond func(path string, q url.Values) (int, string)) func() []recordedRequest {
	t.Helper()
	var mu sync.Mutex
	var got []recordedRequest
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch {
		case strings.HasSuffix(r.URL.Path, "/capabilities"):
			features := `"staged_writes":true`
			if advertise {
				features += `,"report_waste":true`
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

const wasteBody = `{"data":[
 {"id":7,"name":"cheap flights","verdict":"waste","sure":99,"sure_over_target":99,"action":"cut","bid_adjust":null,"overspend":71.2,"total_cost":80,"matured_cost":80,"total_leads":0,"est_cpa":310.5,"target_cpa":25,"extra":"x"},
 {"id":8,"name":"running shoes","verdict":"winner","sure":97,"sure_over_target":3,"action":null,"bid_adjust":null,"overspend":0.4,"total_cost":60,"matured_cost":52.1,"total_leads":4,"est_cpa":15,"target_cpa":25,"extra":"y"}],
 "breakdown":"keyword",
 "totals":{"wasted":182.5,"wasted_rows":3,"cut":150,"bid_down":32.5,"watch":20,"watch_rows":1,"spend":242,"rows":5,"false_share":0.04},
 "model":{"mode":"roas"},
 "fixes":{"google":{"name":"Google Ads","lists":[{"title":"Negative keywords","where":"Tools › Shared library › Negative keyword lists","text":"[cheap flights]","count":1,"saves":80,"overlaps":false},
   {"title":"Bid changes","where":"Keywords","text":"cheap flights\t-50%","count":1,"saves":32.5,"overlaps":true}],"note":null},
  "meta":{"name":"Meta Ads","lists":[],"note":"Nothing to exclude on Meta."}},
 "listed":2,"matching":4,"limit":2,"offset":0,"truncated":false,"currency":"USD"}`

func wasteAnswers(body string) func(string, url.Values) (int, string) {
	return func(path string, q url.Values) (int, string) { return 200, body }
}

// Every flag reaches the query as the server names it, and --json passes the
// answer on as the server sent it.
func TestReportWasteSendsItsFlagsAndPassesTheAnswerOn(t *testing.T) {
	requests := wasteServer(t, true, wasteAnswers(wasteBody))
	stdout, stderr, err := executeCommand("report", "waste", "--breakdown", "c1", "--target-roas", "2", "--payout", "12.5",
		"--verdict", "WASTE,watch", "--platform", "google,meta", "--limit", "10", "--offset", "20", "--period", "last30", "--json")
	if err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	reqs := requests()
	if len(reqs) != 1 || reqs[0].path != "reports/waste" {
		t.Fatalf("want one GET reports/waste, got %v", reqs)
	}
	q := reqs[0].query
	want := map[string]string{"breakdown": "c1", "target_roas": "2", "payout": "12.5", "verdict": "waste,watch",
		"platform": "google,meta", "limit": "10", "offset": "20", "period": "last30"}
	for k, v := range want {
		if q.Get(k) != v {
			t.Errorf("query %s = %q, want %q (%v)", k, q.Get(k), v, q)
		}
	}
	if q.Has("target_cpa") {
		t.Errorf("no target_cpa was given: %v", q)
	}
	var answer map[string]interface{}
	if err := json.Unmarshal([]byte(stdout), &answer); err != nil {
		t.Fatalf("--json prints the answer: %v\n%s", err, stdout)
	}
	if answer["fixes"] == nil || answer["totals"] == nil || stderr != "" {
		t.Errorf("--json keeps the whole answer and stderr empty; stderr %q, %s", stderr, stdout)
	}
}

// A table keeps the columns that judge a row, and one note under it gives the
// money wasted, where the next page starts and how to get the lists.
func TestReportWasteTableSaysWhatIsWasted(t *testing.T) {
	wasteServer(t, true, wasteAnswers(wasteBody))
	stdout, stderr, err := executeCommand("report", "waste", "--table")
	if err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	if !strings.Contains(stdout, "cheap flights") || strings.Contains(stdout, "extra") {
		t.Errorf("table: the judging columns only:\n%s", stdout)
	}
	want := "Wasted: $182.50 of $242.00 spend, on 3 row(s) (cuts $150.00, lower bids $32.50). " +
		"Watching $20.00 on 1 row(s). About 4% of the rows called waste are expected to be within the target after all. " +
		"2 of 4 listed: --offset 2 reads on. Lists to paste: add --fixes"
	if !strings.Contains(stderr, want) {
		t.Errorf("stderr = %q, want it to contain %q", stderr, want)
	}
}

func TestReportWastePaginationUsesTheListedRows(t *testing.T) {
	var answer wasteAnswer
	if err := json.Unmarshal([]byte(wasteBody), &answer); err != nil {
		t.Fatal(err)
	}
	for _, capped := range []bool{false, true} {
		answer.Truncated = capped
		answer.Offset, answer.Listed, answer.Matching = 0, 2, 4
		note := wasteSummaryNote(answer, nil)
		if !strings.Contains(note, "--offset 2 reads on") {
			t.Errorf("capped=%t: missing next offset in %q", capped, note)
		}
		if strings.Contains(note, "5000 costliest rows") != capped {
			t.Errorf("capped=%t: inconsistent scoring cap note in %q", capped, note)
		}
		for _, page := range []struct{ offset, listed int }{{2, 2}, {2, 0}, {4, 0}} {
			answer.Offset, answer.Listed = page.offset, page.listed
			if note := wasteSummaryNote(answer, nil); strings.Contains(note, "reads on") {
				t.Errorf("capped=%t at offset %d, listed %d: recommended paging in %q", capped, page.offset, page.listed, note)
			}
		}
	}
	spec, ok := findMCPDeferredSpec("report_waste")
	if !ok || !strings.Contains(spec.Note, "offset + listed >= matching or listed is zero") ||
		!strings.Contains(spec.Note, "truncated means the scoring cap") {
		t.Errorf("report_waste must explain paging and the distinct scoring cap, got %q", spec.Note)
	}
}

// --fixes prints each platform's lists as text to paste, with what each saves.
func TestReportWasteFixesPrintsTheLists(t *testing.T) {
	wasteServer(t, true, wasteAnswers(wasteBody))
	stdout, stderr, err := executeCommand("report", "waste", "--fixes", "--table")
	if err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	for _, want := range []string{
		"== Google Ads\n",
		"-- Negative keywords (1, saves $80.00)\nTools › Shared library › Negative keyword lists\n\n[cheap flights]\n",
		"-- Bid changes (1, saves $32.50, overlapping the lists above)\n",
		"== Meta Ads\nNothing to exclude on Meta.\n",
	} {
		if !strings.Contains(stdout, want) {
			t.Errorf("--fixes output lacks %q:\n%s", want, stdout)
		}
	}
	if strings.Index(stdout, "Google Ads") > strings.Index(stdout, "Meta Ads") {
		t.Errorf("platforms print in their fixed order:\n%s", stdout)
	}
}

// What the server would refuse is refused before any request, naming the flag.
func TestReportWasteRefusesWhatItCannotRead(t *testing.T) {
	cases := []struct {
		args []string
		says string
	}{
		{[]string{"--target-cpa", "abc"}, "--target-cpa"},
		{[]string{"--target-cpa", "0"}, "--target-cpa"},
		{[]string{"--target-cpa", "0.000"}, "--target-cpa"},
		{[]string{"--target-roas", "1e3"}, "--target-roas"},
		{[]string{"--payout", "$5"}, "--payout"},
		{[]string{"--payout", "1.1234567"}, "--payout"},
		{[]string{"--target-cpa", "5", "--payout", "3"}, "--target-cpa"},
		{[]string{"--target-cpa", "5", "--target-roas", "2"}, "--target-cpa"},
		{[]string{"--verdict", "waste,bad"}, "verdict"},
		{[]string{"--platform", "yahoo"}, "platform"},
		{[]string{"--limit", "x"}, "--limit"},
		{[]string{"--offset", "-1"}, "--offset"},
	}
	for _, c := range cases {
		t.Run(strings.Join(c.args, " "), func(t *testing.T) {
			requests := wasteServer(t, true, wasteAnswers(wasteBody))
			stdout, _, err := executeCommand(append([]string{"report", "waste", "--json"}, c.args...)...)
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

// A server from before the waste report answers 404: the hint names the
// upgrade and the command that works there.
func TestReportWasteOnAServerWithoutIt(t *testing.T) {
	wasteServer(t, false, func(string, url.Values) (int, string) {
		return 404, `{"error":{"message":"Not found"}}`
	})
	_, _, err := executeCommand("report", "waste", "--json")
	if err == nil {
		t.Fatal("want an error")
	}
	if h := hintFor(err); !strings.Contains(h, "1.9.81") || !strings.Contains(h, "report losers") {
		t.Errorf("hint = %q", h)
	}
}

// losersBreakdown serves n zero-conversion rows numbered from first, and the
// waste report's odds for them: sure(i) for row i.
func losersBreakdown(first, n int, sure func(id int) int) func(string, url.Values) (int, string) {
	return func(path string, q url.Values) (int, string) {
		limit, _ := strconv.Atoi(q.Get("limit"))
		offset, _ := strconv.Atoi(q.Get("offset"))
		if limit == 0 {
			limit = 50
		}
		var rows []string
		for i := offset; i < n && i < offset+limit; i++ {
			id := first + i
			if strings.HasSuffix(path, "/reports/waste") {
				rows = append(rows, fmt.Sprintf(`{"id":%d,"sure_over_target":%d}`, id, sure(id)))
			} else {
				rows = append(rows, fmt.Sprintf(`{"id":%d,"name":"kw%d","total_clicks":%d,"total_leads":0,"total_cost":5,"total_net":-5}`, id, id, 100+n-i))
			}
		}
		switch {
		case strings.HasSuffix(path, "/reports/waste"):
			return 200, fmt.Sprintf(`{"data":[%s],"matching":%d,"limit":%d,"offset":%d}`, strings.Join(rows, ","), n, limit, offset)
		case strings.HasSuffix(path, "/reports/breakdown"):
			return 200, fmt.Sprintf(`{"data":[%s],"breakdown":"keyword","truncated":%t,"limit":%d,"offset":%d}`, strings.Join(rows, ","), offset+limit < n, limit, offset)
		}
		return 200, `{"data":{}}`
	}
}

// losers reads the odds for every row it lists, page by page, keyed by id
// however large (fmt.Sprint(1e6) is "1e+06"), and holds back the rows under
// --min-sure with a note counting them.
func TestLosersReadsTheWasteOddsAndHoldsBackTheUnsure(t *testing.T) {
	const first, n = 1000000, 700
	requests := wasteServer(t, true, losersBreakdown(first, n, func(id int) int {
		if id%10 == 0 {
			return 60
		}
		return 95
	}))
	stdout, stderr, err := executeCommand("report", "losers", "--breakdown", "keyword", "--no-attribution-check", "--json")
	if err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	var answer struct {
		Data []map[string]interface{} `json:"data"`
	}
	if err := json.Unmarshal([]byte(stdout), &answer); err != nil {
		t.Fatal(err)
	}
	if len(answer.Data) != 630 {
		t.Errorf("want the 630 rows 95%% sure, got %d", len(answer.Data))
	}
	for _, r := range answer.Data {
		if r["sure_over_target"] != float64(95) || !strings.HasSuffix(fmt.Sprint(r["reason"]), "; 95% sure it loses money") {
			t.Fatalf("each row carries its odds: %v", r)
		}
	}
	if !strings.Contains(stderr, "70 row(s) the waste model is less than 90% sure lose money aren't listed") {
		t.Errorf("stderr = %q", stderr)
	}
	var pages []string
	for _, r := range requests() {
		if r.path == "reports/waste" {
			pages = append(pages, r.query.Get("offset")+"+"+r.query.Get("limit"))
			if r.query.Get("breakdown") != "keyword" {
				t.Errorf("the odds are asked of the same breakdown: %v", r.query)
			}
			// The breakdown counts every click; the waste report only real ones unless told.
			if r.query.Get("show") != "all" {
				t.Errorf("the odds are asked of the same clicks as the rows: %v", r.query)
			}
		}
	}
	if got := strings.Join(pages, " "); got != "0+500 500+500" {
		t.Errorf("odds pages read: %s", got)
	}

	// --min-sure 0 lists every row, each with its odds.
	stdout, stderr, err = executeCommand("report", "losers", "--breakdown", "keyword", "--no-attribution-check", "--min-sure", "0", "--json")
	if err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	answer.Data = nil
	if err := json.Unmarshal([]byte(stdout), &answer); err != nil {
		t.Fatal(err)
	}
	if len(answer.Data) != n || strings.Contains(stderr, "aren't listed") {
		t.Errorf("--min-sure 0: want all %d rows and no hold-back note, got %d, stderr %q", n, len(answer.Data), stderr)
	}
}

// A key whose role may not read the waste report still gets its losers,
// without odds, and one note saying why none were held back.
func TestLosersWithoutTheRightToTheOdds(t *testing.T) {
	base := losersBreakdown(1, 3, func(int) int { return 99 })
	wasteServer(t, true, func(path string, q url.Values) (int, string) {
		if strings.HasSuffix(path, "/reports/waste") {
			return 403, `{"error":{"message":"Forbidden"}}`
		}
		return base(path, q)
	})
	stdout, stderr, err := executeCommand("report", "losers", "--breakdown", "keyword", "--no-attribution-check", "--json")
	if err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	var answer struct {
		Data []map[string]interface{} `json:"data"`
	}
	if err := json.Unmarshal([]byte(stdout), &answer); err != nil {
		t.Fatal(err)
	}
	if len(answer.Data) != 3 || !strings.Contains(stderr, "may not read the waste report (it needs access_to_campaign_data)") {
		t.Errorf("want 3 rows and the role note, got %d, stderr %q", len(answer.Data), stderr)
	}
}

// A failure of the odds' request is the command's failure, with its hint.
func TestLosersOddsRequestFailing(t *testing.T) {
	base := losersBreakdown(1, 3, func(int) int { return 99 })
	wasteServer(t, true, func(path string, q url.Values) (int, string) {
		if strings.HasSuffix(path, "/reports/waste") {
			return 500, `{"error":{"message":"boom"}}`
		}
		return base(path, q)
	})
	stdout, _, err := executeCommand("report", "losers", "--breakdown", "keyword", "--no-attribution-check", "--json")
	if err == nil {
		t.Fatalf("want an error, got %s", stdout)
	}
	if hint := hintFor(err); !strings.Contains(hint, "p202 report waste") || strings.Contains(hint, "--min-sure") || stdout != "" {
		t.Errorf("hint = %q, stdout %q", hint, stdout)
	}
	if code := exitCodeForError(err); code != ExitServer {
		t.Errorf("exit code = %d, want %d", code, ExitServer)
	}
}

// A period the waste model can't judge (a 422 naming target_cpa: no recorded revenue; or payout: revenue in several
// currencies) still lists the losers, without odds, at any --min-sure, with a note saying why and that --payout
// supplies the missing value. With --payout given, the note doesn't ask for it again.
func TestLosersWhenTheWasteModelCannotJudge(t *testing.T) {
	refusals := map[string]struct{ body, why string }{
		"target_cpa": {
			`{"error":true,"message":"The rows cannot be judged as asked","status":422,"code":"validation_failed","field_errors":{"target_cpa":"is needed: these clicks have no recorded revenue to judge them by. Give target_cpa (the most a conversion may cost), or payout (what a conversion is worth)"}}`,
			"no recorded revenue to value a conversion by",
		},
		"payout": {
			`{"error":true,"message":"The rows cannot be judged as asked","status":422,"code":"validation_failed","field_errors":{"payout":"is needed: some of this period's revenue was recorded in another currency than USD (other_currencies), so the recorded revenue cannot value a conversion. Give payout (what a conversion is worth) or target_cpa (the most a conversion may cost)"}}`,
			"recorded in another currency",
		},
	}
	for field, refusal := range refusals {
		for _, minSure := range []string{"90", "0"} {
			t.Run(field+"/min-sure "+minSure, func(t *testing.T) {
				base := losersBreakdown(1, 3, func(int) int { return 99 })
				requests := wasteServer(t, true, func(path string, q url.Values) (int, string) {
					if strings.HasSuffix(path, "/reports/waste") {
						return 422, refusal.body
					}
					return base(path, q)
				})
				stdout, stderr, err := executeCommand("report", "losers", "--breakdown", "keyword", "--no-attribution-check", "--min-sure", minSure, "--json")
				if err != nil {
					t.Fatalf("%v (stderr %q)", err, stderr)
				}
				var answer struct {
					Data []map[string]interface{} `json:"data"`
				}
				if err := json.Unmarshal([]byte(stdout), &answer); err != nil {
					t.Fatal(err)
				}
				if len(answer.Data) != 3 {
					t.Errorf("want the 3 rows listed, got %d", len(answer.Data))
				}
				for _, r := range answer.Data {
					if _, ok := r["sure_over_target"]; ok {
						t.Errorf("a row without odds carries none: %v", r)
					}
				}
				if !strings.Contains(stderr, refusal.why) || !strings.Contains(stderr, "listed without their odds") ||
					!strings.Contains(stderr, "pass --payout") {
					t.Errorf("stderr = %q", stderr)
				}
				asked := false
				for _, r := range requests() {
					asked = asked || r.path == "reports/waste"
				}
				if !asked {
					t.Error("the odds were never asked for")
				}
			})
		}
	}

	t.Run("with --payout", func(t *testing.T) {
		base := losersBreakdown(1, 3, func(int) int { return 99 })
		wasteServer(t, true, func(path string, q url.Values) (int, string) {
			if strings.HasSuffix(path, "/reports/waste") {
				return 422, `{"error":true,"message":"The rows cannot be judged as asked","status":422,"field_errors":{"target_roas":"must be more than 0"}}`
			}
			return base(path, q)
		})
		stdout, stderr, err := executeCommand("report", "losers", "--breakdown", "keyword", "--no-attribution-check", "--payout", "20", "--json")
		if err != nil {
			t.Fatalf("%v (stderr %q)", err, stderr)
		}
		if !strings.Contains(stdout, `"kw1"`) || !strings.Contains(stderr, "target_roas must be more than 0") || strings.Contains(stderr, "pass --payout") {
			t.Errorf("stdout %q, stderr %q", stdout, stderr)
		}
	})
}

func TestLosersMinSureRefusals(t *testing.T) {
	for _, args := range [][]string{
		{"--min-sure", "100"},
		{"--min-sure", "-1"},
		{"--min-sure", "80", "--max-cpc", "0.5"},
	} {
		t.Run(strings.Join(args, " "), func(t *testing.T) {
			requests := wasteServer(t, true, losersBreakdown(1, 3, func(int) int { return 99 }))
			_, _, err := executeCommand(append([]string{"report", "losers", "--json"}, args...)...)
			if err == nil {
				t.Fatal("want a refusal")
			}
			if code := exitCodeForError(err); code != ExitValidation || !strings.Contains(err.Error(), "--min-sure") {
				t.Errorf("exit %d: %v", code, err)
			}
			if n := len(requests()); n != 0 {
				t.Errorf("refused before any request, got %d", n)
			}
		})
	}
}

func TestWasteRowKeyIsOneStringPerId(t *testing.T) {
	for _, c := range []struct {
		in   interface{}
		want string
	}{
		{float64(1000000), "1000000"},
		{json.Number("1000000"), "1000000"},
		{json.RawMessage("1000000"), "1000000"},
		{"1000000", "1000000"},
		{12, "12"},
		{"US", "US"},
	} {
		if got, ok := wasteRowKey(c.in); !ok || got != c.want {
			t.Errorf("wasteRowKey(%#v) = %q %v, want %q", c.in, got, ok, c.want)
		}
	}
	for _, in := range []interface{}{nil, "", true} {
		if _, ok := wasteRowKey(in); ok {
			t.Errorf("wasteRowKey(%#v) names no row", in)
		}
	}
}

func TestReportWasteUsesAccountCurrency(t *testing.T) {
	wasteServer(t, true, wasteAnswers(strings.Replace(wasteBody, `"currency":"USD"`, `"currency":"EUR"`, 1)))
	_, stderr, err := executeCommand("report", "waste", "--table")
	if err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"182.50 EUR of 242.00 EUR spend", "cuts 150.00 EUR", "lower bids 32.50 EUR", "Watching 20.00 EUR"} {
		if !strings.Contains(stderr, want) {
			t.Errorf("stderr = %q, want it to contain %q", stderr, want)
		}
	}
}
