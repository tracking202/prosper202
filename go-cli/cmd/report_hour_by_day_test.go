package cmd

import (
	"encoding/json"
	"fmt"
	"net/http"
	"net/http/httptest"
	"net/url"
	"strings"
	"sync"
	"testing"
)

// hourByDayServer advertises the hour-by-day report (or not) and answers
// every other request with respond, recording each request.
func hourByDayServer(t *testing.T, advertise bool, respond func(path string, q url.Values) (int, string)) func() []recordedRequest {
	t.Helper()
	var mu sync.Mutex
	var got []recordedRequest
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch {
		case strings.HasSuffix(r.URL.Path, "/capabilities"):
			features := `"staged_writes":true`
			if advertise {
				features += `,"report_hour_by_day":true`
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

// hourByDayBody is an every-day answer: nights 0-5 off, 18-21 raised 50%,
// 9 lowered 20%, the rest unchanged.
func hourByDayBody() string {
	var cells []string
	for h := 0; h < 24; h++ {
		off, adj, verdict := "false", "0", "unsure"
		switch {
		case h < 6:
			off, adj, verdict = "true", "null", "losing"
		case h >= 18 && h <= 21:
			adj, verdict = "50", "winning"
		case h == 9:
			adj = "-20"
		}
		cells = append(cells, fmt.Sprintf(`{"day_of_week":null,"day_name":"Every day","hour_of_day":%d,"total_cost":100,"total_leads":%d,"chance_worse":50,"verdict":"%s","bid_adjust":%s,"off":%s}`, h, h, verdict, adj, off))
	}
	return `{"data":[` + strings.Join(cells, ",") + `],
 "metric":"cpa","metric_set":false,"exposure":"cost","same_every_day":true,"max_increase":50,"fitted":true,"not_fitted_reason":null,
 "target":20.5,"target_set":false,"average":20.5,
 "summary":{"losing_hours":6,"losing_exposure":600,"lost":512.25,"winning_hours":4,"thin_hours":0,"hours_off":6,"exposure_off":600},
 "prior_strength":{"cells":10,"hours":20,"days":30},
 "schedule":[],
 "paste":{"google_ads":"Day\tFrom\tTo\tBid adjustment\nMonday\t6:00 AM\t12:00 AM\t0%\n","microsoft_ads":"Target\tFrom Hour\tFrom Minute\tTo Hour\tTo Minute\tBid Adjustment\nEvery day\t6\t0\t24\t0\t0","meta_tiktok":"Every day: 6:00 AM to 12:00 AM"},
 "window":{"from":1790000000,"to":1792419199,"defaulted":true},
 "late_sales":{"horizon_days":30,"curve":"blended","median_days":1.5,"hours_adjusted":5,"least_arrived":0.4},
 "timezone":"America/Chicago","currency":"USD"}`
}

func hourByDayAnswers(status int, body string) func(string, url.Values) (int, string) {
	return func(string, url.Values) (int, string) { return status, body }
}

// Every flag reaches the query as the server names it, and --json passes the
// answer on as the server sent it.
func TestReportHourByDaySendsItsFlagsAndPassesTheAnswerOn(t *testing.T) {
	requests := hourByDayServer(t, true, hourByDayAnswers(200, hourByDayBody()))
	stdout, stderr, err := executeCommand("report", "hour-by-day", "--metric", "ROAS", "--target", "2.5", "--max-increase", "30",
		"--same-every-day", "--aff-campaign-id", "7", "--period", "last30", "--json")
	if err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	reqs := requests()
	if len(reqs) != 1 || reqs[0].path != "reports/hour-by-day" {
		t.Fatalf("want one GET reports/hour-by-day, got %v", reqs)
	}
	want := map[string]string{"metric": "roas", "target": "2.5", "max_increase": "30", "same_every_day": "1",
		"aff_campaign_id": "7", "period": "last30"}
	for k, v := range want {
		if reqs[0].query.Get(k) != v {
			t.Errorf("query %s = %q, want %q (%v)", k, reqs[0].query.Get(k), v, reqs[0].query)
		}
	}
	var answer map[string]interface{}
	if err := json.Unmarshal([]byte(stdout), &answer); err != nil {
		t.Fatalf("--json prints the answer: %v\n%s", err, stdout)
	}
	if answer["paste"] == nil || answer["summary"] == nil || stderr != "" {
		t.Errorf("--json keeps the whole answer and stderr empty; stderr %q", stderr)
	}
}

// The table is the bid adjustment per day and hour, and one note sums it up.
func TestReportHourByDayTableIsTheBidGrid(t *testing.T) {
	requests := hourByDayServer(t, true, hourByDayAnswers(200, hourByDayBody()))
	stdout, stderr, err := executeCommand("report", "hour-by-day", "--table")
	if err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	if q := requests()[0].query; q.Has("metric") || q.Has("target") || q.Has("same_every_day") || q.Has("max_increase") {
		t.Errorf("flags not given are not sent: %v", q)
	}
	lines := strings.Split(strings.TrimRight(stdout, "\n"), "\n")
	if len(lines) != 3 {
		t.Fatalf("a header, a rule and one row for every day, got:\n%s", stdout)
	}
	header := strings.Fields(lines[0])
	if len(header) != 25 || header[0] != "day" || header[1] != "0" || header[24] != "23" {
		t.Errorf("columns are the day then the hours 0 to 23: %q", header)
	}
	row := strings.Fields(lines[2])
	// "Every day" is two words; the hours left unchanged are blank, so the
	// row reads: Every day, six offs, -20, four +50s.
	wantRow := []string{"Every", "day", "off", "off", "off", "off", "off", "off", "-20", "+50", "+50", "+50", "+50"}
	if strings.Join(row, " ") != strings.Join(wantRow, " ") {
		t.Errorf("row = %q, want %q", row, wantRow)
	}
	if i, j := strings.Index(lines[2], "-20"), strings.Index(lines[2], "+50"); i < 0 || j < i {
		t.Errorf("-20 (hour 9) comes before the +50s (18-21): %q", lines[2])
	}
	for _, want := range []string{
		"Judged on cpa against the average, $20.50 (average $20.50), in America/Chicago.",
		"6 hour(s) 80% sure or more to miss it ($600.00 spent, $512.25 over target); 6 to switch off ($600.00 spent in them); 4 beating it; 0 thin.",
		"5 hour(s) have sales still to come and are counted at the share already in (delay curve: blended).",
		"Read the last 28 whole days; pass --period for another window.",
		"--paste google, microsoft or meta",
	} {
		if !strings.Contains(stderr, want) {
			t.Errorf("stderr lacks %q:\n%s", want, stderr)
		}
	}
}

// --paste prints one platform's schedule and nothing else, even under --json.
func TestReportHourByDayPastePrintsOneSchedule(t *testing.T) {
	hourByDayServer(t, true, hourByDayAnswers(200, hourByDayBody()))
	for flag, want := range map[string]string{
		"google":    "Day\tFrom\tTo\tBid adjustment\nMonday\t6:00 AM\t12:00 AM\t0%\n",
		"Microsoft": "Target\tFrom Hour\tFrom Minute\tTo Hour\tTo Minute\tBid Adjustment\nEvery day\t6\t0\t24\t0\t0\n",
		"meta":      "Every day: 6:00 AM to 12:00 AM\n",
	} {
		stdout, stderr, err := executeCommand("report", "hour-by-day", "--paste", flag, "--json")
		if err != nil {
			t.Fatalf("--paste %s: %v (stderr %q)", flag, err, stderr)
		}
		if stdout != want || stderr != "" {
			t.Errorf("--paste %s printed %q (stderr %q), want %q", flag, stdout, stderr, want)
		}
	}
}

// A window with nothing to judge says why, on stdout, and is not a failure.
func TestReportHourByDaySaysWhyItCannotJudge(t *testing.T) {
	var cells []string
	for h := 0; h < 24; h++ {
		cells = append(cells, fmt.Sprintf(`{"day_of_week":null,"day_name":"Every day","hour_of_day":%d,"verdict":null,"bid_adjust":null,"off":null}`, h))
	}
	body := `{"data":[` + strings.Join(cells, ",") + `],"metric":"cpa","fitted":false,"not_fitted_reason":"no conversions in this window",` +
		`"summary":null,"paste":null,"target":null,"average":null}`
	hourByDayServer(t, true, hourByDayAnswers(200, body))
	stdout, _, err := executeCommand("report", "hour-by-day", "--table", "--same-every-day")
	if err != nil {
		t.Fatal(err)
	}
	if stdout != "Nothing to judge in this window: no conversions in this window.\n" {
		t.Errorf("stdout = %q", stdout)
	}
}

// What the server would refuse is refused before any request, naming the
// flag, with what to do instead.
func TestReportHourByDayRefusesBeforeAsking(t *testing.T) {
	requests := hourByDayServer(t, true, hourByDayAnswers(200, hourByDayBody()))
	for _, c := range []struct {
		args []string
		msg  string
		hint string
	}{
		{[]string{"--target", "25"}, "--target needs --metric", "--metric cpa, roas, conv_rate or epc"},
		{[]string{"--metric", "cpa", "--target", "$25"}, `invalid --target "$25"`, "no currency"},
		{[]string{"--metric", "cpa", "--target", "0"}, `invalid --target "0"`, "--metric cpa --target 25"},
		{[]string{"--max-increase", "1000"}, `invalid --max-increase "1000"`, "default 50"},
		{[]string{"--max-increase", "-5"}, `invalid --max-increase "-5"`, "default 50"},
		{[]string{"--metric", "cpc"}, "cpc", ""},
		{[]string{"--paste", "bing"}, "bing", ""},
	} {
		_, _, err := executeCommand(append([]string{"report", "hour-by-day"}, c.args...)...)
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
	if n := len(requests()); n != 0 {
		t.Errorf("nothing refused reaches the server, got %d requests", n)
	}
}

// A server without the report gets a hint naming the upgrade and the reports
// it does have; one that has it gets its own 404 unhinted.
func TestReportHourByDayOnAServerWithoutIt(t *testing.T) {
	hourByDayServer(t, false, hourByDayAnswers(404, `{"error":true,"message":"Not found","status":404}`))
	_, _, err := executeCommand("report", "hour-by-day")
	if err == nil || !strings.Contains(hintFor(err), "upgrade Prosper202 to 1.9.81") || !strings.Contains(hintFor(err), "report daypart") {
		t.Errorf("want the upgrade hint, got %v / %q", err, hintFor(err))
	}

	hourByDayServer(t, true, hourByDayAnswers(404, `{"error":true,"message":"Campaign not found","status":404}`))
	_, _, err = executeCommand("report", "hour-by-day", "--aff-campaign-id", "9")
	if err == nil || strings.Contains(hintFor(err), "upgrade Prosper202") {
		t.Errorf("a server with the report keeps its own 404: %v / %q", err, hintFor(err))
	}
}

// --paste on a window with nothing to judge fails, with stdout empty, so a
// script writing the schedule to a file never gets a sentence instead.
func TestReportHourByDayPasteFailsWhenItCannotJudge(t *testing.T) {
	var cells []string
	for h := 0; h < 24; h++ {
		cells = append(cells, fmt.Sprintf(`{"day_of_week":null,"day_name":"Every day","hour_of_day":%d,"verdict":null,"bid_adjust":null,"off":null}`, h))
	}
	body := `{"data":[` + strings.Join(cells, ",") + `],"metric":"cpa","fitted":false,"not_fitted_reason":"no conversions in this window",` +
		`"summary":null,"paste":null,"target":null,"average":null}`
	hourByDayServer(t, true, hourByDayAnswers(200, body))
	stdout, _, err := executeCommand("report", "hour-by-day", "--paste", "google")
	if err == nil || stdout != "" {
		t.Fatalf("--paste on an unjudged window: err %v, stdout %q", err, stdout)
	}
	if code := exitCodeForError(err); code != ExitValidation {
		t.Errorf("exit code %d, want %d", code, ExitValidation)
	}
	if !strings.Contains(err.Error(), "no conversions in this window") || !strings.Contains(hintFor(err), "--period") {
		t.Errorf("error %q, hint %q", err, hintFor(err))
	}
}

// An hour not judged (no cost) reads "-" in the grid, the note counts it,
// and money is in the account's currency.
func TestReportHourByDayMarksHoursNotJudged(t *testing.T) {
	body := strings.Replace(hourByDayBody(), `"hour_of_day":2,"total_cost":100,"total_leads":2,"chance_worse":50,"verdict":"losing","bid_adjust":null,"off":true`,
		`"hour_of_day":2,"total_cost":0,"total_leads":2,"chance_worse":null,"verdict":"not_judged","bid_adjust":null,"off":false`, 1)
	body = strings.Replace(body, `"hours_off":6,`, `"hours_off":5,"hours_not_judged":1,`, 1)
	body = strings.Replace(body, `"currency":"USD"`, `"currency":"EUR"`, 1)
	if !strings.Contains(body, `"verdict":"not_judged"`) || !strings.Contains(body, `"hours_not_judged":1`) || !strings.Contains(body, `"EUR"`) {
		t.Fatal("the planted body did not change")
	}
	hourByDayServer(t, true, hourByDayAnswers(200, body))
	stdout, stderr, err := executeCommand("report", "hour-by-day", "--table")
	if err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	lines := strings.Split(strings.TrimRight(stdout, "\n"), "\n")
	row := strings.Fields(lines[len(lines)-1])
	if len(row) < 6 || row[2] != "off" || row[3] != "off" || row[4] != "-" || row[5] != "off" {
		t.Errorf("hour 2 reads -, the hours around it off: %q", row)
	}
	for _, want := range []string{"20.50 EUR (average 20.50 EUR)", "600.00 EUR spent", "1 hour(s) with no cost are not judged and are left out of the schedule."} {
		if !strings.Contains(stderr, want) {
			t.Errorf("stderr lacks %q:\n%s", want, stderr)
		}
	}
	if strings.Contains(stderr, "$") {
		t.Errorf("a EUR account's note shows $:\n%s", stderr)
	}
}

// A window that does not reach the whole week has no schedule: --paste fails
// with the server's reason and stdout empty, and the note says why instead of
// offering --paste.
func TestReportHourByDayPasteFailsWithoutTheWholeWeek(t *testing.T) {
	reason := "No schedule to paste: a schedule covers every hour of the week, and this window does not reach 129 of its 168 hours (Tuesday 3:00 PM to 12:00 AM; Wednesday, Thursday, Friday, Saturday and Sunday all day), so the schedule would switch them off; pick a longer window (a week reaches every hour, two weeks across a spring-forward change)"
	body := strings.Replace(hourByDayBody(), `"not_fitted_reason":null,`, `"not_fitted_reason":null,"not_scheduled_reason":"`+reason+`",`, 1)
	body = strings.Replace(body, `"schedule":[],`, `"schedule":null,`, 1)
	body = body[:strings.Index(body, `"paste":{`)] + `"paste":null,` + body[strings.Index(body, `"timezone"`):]
	if !strings.Contains(body, `"not_scheduled_reason":"No schedule`) || !strings.Contains(body, `"paste":null`) {
		t.Fatal("the planted body did not change")
	}
	hourByDayServer(t, true, hourByDayAnswers(200, body))
	stdout, _, err := executeCommand("report", "hour-by-day", "--paste", "meta")
	if err == nil || stdout != "" {
		t.Fatalf("--paste without the whole week: err %v, stdout %q", err, stdout)
	}
	if code := exitCodeForError(err); code != ExitValidation {
		t.Errorf("exit code %d, want %d", code, ExitValidation)
	}
	if !strings.Contains(err.Error(), "does not reach 129 of its 168 hours") || !strings.Contains(hintFor(err), "--period") {
		t.Errorf("error %q, hint %q", err, hintFor(err))
	}

	stdout, stderr, err := executeCommand("report", "hour-by-day", "--table")
	if err != nil || stdout == "" {
		t.Fatalf("the grid without a schedule: err %v (stderr %q)", err, stderr)
	}
	if !strings.Contains(stderr, "does not reach 129 of its 168 hours") || strings.Contains(stderr, "add --paste") {
		t.Errorf("the note should say why there is no schedule, not offer --paste:\n%s", stderr)
	}
}

// With no delay measured, the note says the last days are read as recorded.
func TestReportHourByDaySaysWhenNoDelayIsMeasured(t *testing.T) {
	body := strings.Replace(hourByDayBody(),
		`"late_sales":{"horizon_days":30,"curve":"blended","median_days":1.5,"hours_adjusted":5,"least_arrived":0.4}`,
		`"late_sales":{"horizon_days":30,"curve":"preset","median_days":null,"hours_adjusted":0,"least_arrived":1}`, 1)
	if body == hourByDayBody() {
		t.Fatal("the fixture's late_sales was not replaced")
	}
	hourByDayServer(t, true, hourByDayAnswers(200, body))
	_, stderr, err := executeCommand("report", "hour-by-day", "--table")
	if err != nil {
		t.Fatalf("%v (stderr %q)", err, stderr)
	}
	if !strings.Contains(stderr, "No delay from click to sale is measured yet") || strings.Contains(stderr, "sales still to come and are counted") {
		t.Errorf("stderr:\n%s", stderr)
	}
}
