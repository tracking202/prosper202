package cmd

import (
	"strings"
	"testing"
)

const ltvPaybackAnswer = `{"data":[
 {"id":10,"name":"Search","verdict":"scale","spend":3000,"new_customers":20,"new_on_trial":3,"cac":150,
  "payback_months":4.2,"payback_low":3.1,"payback_high":6.0,"ltv":2400,"ltv_cac":16,"ltv_cac_low":11,"ltv_cac_high":21,
  "confidence":"medium","measured":{"basis":"source"}},
 {"id":20,"name":"Social","verdict":"unsure","spend":1000,"new_customers":2,"new_on_trial":0,"cac":500,
  "payback_months":14.1,"payback_low":5.2,"payback_high":null,"ltv":2400,"ltv_cac":4.8,"ltv_cac_low":0.6,
  "ltv_cac_high":12.5,"confidence":"low","customers_to_settle":7,"measured":{"basis":"account"}},
 {"id":30,"name":"Video","verdict":"keep","spend":500,"new_customers":4,"new_on_trial":1,"cac":125,
  "payback_months":8,"payback_low":5,"payback_high":13,"ltv":900,"ltv_cac":7.2,"ltv_cac_low":2.1,"ltv_cac_high":14,
  "confidence":"low","measured":{"basis":"blended"}}],
 "total":{"main":"paid","paid":{"payback_months":5.3,"ltv_cac":12.6},"blended":{"payback_months":7.5,"ltv_cac":8.4}},
 "summary":{"sources":3,"verdicts":{"scale":1,"keep":1,"unsure":1,"cut":0,"not_judged":0},
  "spend_by_verdict":{"scale":3000,"keep":500,"unsure":1000,"cut":0,"not_judged":0}},
 "settings":{"gross_margin_pct":80,"gross_margin_source":"saved"},
 "by":"ppc_network","currency":"USD","truncated":false,"limit":50,"offset":0}`

func TestLtvPaybackSendsWhatTheServerReads(t *testing.T) {
	srv := newLtvServer(t, func(ltvRequest) (int, string) { return 200, ltvPaybackAnswer })
	stdout, stderr, err := executeCommand("ltv", "payback", "--gross-margin-pct", "80", "--by", "campaign",
		"--period", "last30", "--other-spend", "12000.5", "--horizon-months", "36",
		"--limit", "20", "--offset", "40")
	if err != nil {
		t.Fatalf("ltv payback: %v", err)
	}
	req := srv.only(t)
	if req.Method != "GET" || req.Path != "/reports/payback" {
		t.Fatalf("request = %s %s", req.Method, req.Path)
	}
	q := queryOf(t, req.RawQuery)
	want := map[string]string{"gross_margin_pct": "80", "by": "campaign", "period": "last30", "other_spend": "12000.5",
		"horizon_months": "36", "limit": "20", "offset": "40"}
	for k, v := range want {
		if q.Get(k) != v {
			t.Errorf("%s = %q, want %q (query %s)", k, q.Get(k), v, req.RawQuery)
		}
	}
	if len(q) != len(want) {
		t.Errorf("query = %s, want only %v", req.RawQuery, want)
	}
	for _, col := range []string{"Search", "Social", "verdict", "unsure", "payback_low", "ltv_cac_high", "new_on_trial",
		"confidence"} {
		if !strings.Contains(strings.ToLower(stdout), strings.ToLower(col)) {
			t.Errorf("table lacks %q:\n%s", col, stdout)
		}
	}
	for _, line := range []string{
		"Account (paid): payback 5.3 months, LTV:CAC 12.6.",
		"Verdicts: 1 scale (spend 3000.00), 1 keep (spend 500.00), 1 too early (spend 1000.00).",
		"2 source(s) have too little history for rates of their own: 1 blended with the account's, 1 on the account's alone.",
		"Gross margin 80%, the one saved on Analyze › Payback.",
	} {
		if !strings.Contains(stderr, line) {
			t.Errorf("stderr note lacks %q:\n%s", line, stderr)
		}
	}
}

func TestLtvPaybackLeavesTheMarginToTheServerWhenNoneIsGiven(t *testing.T) {
	srv := newLtvServer(t, func(ltvRequest) (int, string) { return 200, ltvPaybackAnswer })
	if _, _, err := executeCommand("ltv", "payback"); err != nil {
		t.Fatalf("ltv payback with no margin: %v", err)
	}
	if q := queryOf(t, srv.only(t).RawQuery); q.Has("gross_margin_pct") {
		t.Errorf("sent gross_margin_pct=%q with no flag given", q.Get("gross_margin_pct"))
	}
}

func TestLtvPaybackWithNoMarginSavedSaysWhereToSaveIt(t *testing.T) {
	newLtvServer(t, func(ltvRequest) (int, string) {
		return 422, `{"error":true,"status":422,"message":"gross_margin_pct is required",` +
			`"field_errors":{"gross_margin_pct":"Required: your gross margin as a percent of revenue"}}`
	})
	stdout, _, err := executeCommand("ltv", "payback")
	if err == nil {
		t.Fatal("want the 422 back")
	}
	if code := exitCodeForError(err); code != ExitValidation {
		t.Errorf("exit %d, want %d", code, ExitValidation)
	}
	if h := hintFor(err); !strings.Contains(h, "--gross-margin-pct 80") || !strings.Contains(h, "Analyze › Payback") {
		t.Errorf("hint = %q", h)
	}
	if strings.TrimSpace(stdout) != "" {
		t.Errorf("stdout = %q, want empty", stdout)
	}
}

func TestLtvPaybackJSONKeepsTheAnswerAndPrintsNoNote(t *testing.T) {
	newLtvServer(t, func(ltvRequest) (int, string) { return 200, ltvPaybackAnswer })
	stdout, stderr, err := executeCommand("ltv", "payback", "--gross-margin-pct", "80", "--json")
	if err != nil {
		t.Fatalf("ltv payback --json: %v", err)
	}
	if !strings.Contains(stdout, `"measured"`) || !strings.Contains(stdout, `"blended"`) {
		t.Errorf("--json dropped fields:\n%s", stdout)
	}
	if strings.Contains(stderr, "Account (") {
		t.Errorf("--json printed the people note: %q", stderr)
	}
}

func TestLtvPaybackNoteNamesAnAccountItCouldNotJudge(t *testing.T) {
	note := ltvPaybackNote([]byte(`{"data":[],"total":{"main":null,"paid":null,"blended":null,
		"problems":{"spend":"x","arpa":"y"}}}`))
	if note != "Account: not judged (arpa, spend: see --json total.problems)." {
		t.Errorf("note = %q", note)
	}
	if note := ltvPaybackNote([]byte(`{"data":[],"total":{"main":"paid","paid":{"payback_months":null,"ltv_cac":0.4}}}`)); note !=
		"Account (paid): payback never within 600 months, LTV:CAC 0.4." {
		t.Errorf("note = %q", note)
	}
}

func TestLtvPaybackRefusesWhatTheServerWouldBeforeAnyRequest(t *testing.T) {
	cases := []struct {
		args []string
		want string
	}{
		{[]string{"--gross-margin-pct", "0"}, "above 0"},
		{[]string{"--gross-margin-pct", "100.5"}, "at most 100"},
		{[]string{"--gross-margin-pct", "80abc"}, "plain number"},
		{[]string{"--gross-margin-pct", "-5"}, "plain number"},
		{[]string{"--gross-margin-pct", "80%"}, "plain number"},
		{[]string{"--gross-margin-pct", "1e2"}, "plain number"},
		{[]string{"--gross-margin-pct", "80", "--annual-discount-pct", "15"}, "unknown flag"},
		{[]string{"--gross-margin-pct", "80", "--other-spend", "1e3"}, "--other-spend"},
		{[]string{"--gross-margin-pct", "80", "--horizon-months", "11"}, "12 to 240"},
		{[]string{"--gross-margin-pct", "80", "--horizon-months", "241"}, "12 to 240"},
		{[]string{"--gross-margin-pct", "80", "--horizon-months", "60.5"}, "12 to 240"},
		{[]string{"--gross-margin-pct", "80", "--period", "last7", "--time-from", "2026-10-01"}, "both name the window"},
		{[]string{"--gross-margin-pct", "80", "--limit", "900"}, "--limit must be"},
		{[]string{"--gross-margin-pct", "80", "--by", "keyword"}, "by"},
	}
	for _, tc := range cases {
		srv := newLtvServer(t, nil)
		stdout, _, err := executeCommand(append([]string{"ltv", "payback"}, tc.args...)...)
		if err == nil || !strings.Contains(err.Error(), tc.want) {
			t.Errorf("%v: err = %v, want it to mention %q", tc.args, err, tc.want)
			continue
		}
		if code := exitCodeForError(err); code != ExitValidation {
			t.Errorf("%v: exit %d, want %d", tc.args, code, ExitValidation)
		}
		if hintFor(err) == "" && tc.want != "by" {
			t.Errorf("%v: no hint", tc.args)
		}
		if strings.TrimSpace(stdout) != "" {
			t.Errorf("%v: stdout = %q, want empty on failure", tc.args, stdout)
		}
		if reqs := srv.seen(); len(reqs) != 0 {
			t.Errorf("%v: sent %+v", tc.args, reqs)
		}
	}
}

func TestLtvPaybackOnAnOlderServerNamesTheVersion(t *testing.T) {
	newLtvServer(t, func(ltvRequest) (int, string) {
		return 404, `{"error":true,"message":"Not found","status":404}`
	})
	_, _, err := executeCommand("ltv", "payback", "--gross-margin-pct", "80")
	if err == nil {
		t.Fatal("want an error for a 404")
	}
	if !strings.Contains(hintFor(err), "1.9.81") {
		t.Errorf("hint = %q, want it to name 1.9.81", hintFor(err))
	}
}

func TestLtvPaybackSendsTheCostTargets(t *testing.T) {
	srv := newLtvServer(t, func(ltvRequest) (int, string) { return 200, ltvPaybackAnswer })
	if _, _, err := executeCommand("ltv", "payback", "--gross-margin-pct", "80", "--payback-window-months", "6",
		"--target-ltv-cac", "2.5"); err != nil {
		t.Fatalf("ltv payback: %v", err)
	}
	q := queryOf(t, srv.only(t).RawQuery)
	if q.Get("payback_window_months") != "6" || q.Get("target_ltv_cac") != "2.5" {
		t.Errorf("query = %v", q)
	}
}

func TestLtvPaybackRefusesCostTargetsTheServerWould(t *testing.T) {
	for _, tc := range []struct {
		args []string
		want string
	}{
		{[]string{"--payback-window-months", "0"}, "1 to 60"},
		{[]string{"--payback-window-months", "61"}, "1 to 60"},
		{[]string{"--payback-window-months", "6.5"}, "1 to 60"},
		{[]string{"--target-ltv-cac", "0"}, "above 0"},
		{[]string{"--target-ltv-cac", "101"}, "at most 100"},
		{[]string{"--target-ltv-cac", "3x"}, "plain number"},
	} {
		srv := newLtvServer(t, nil)
		_, _, err := executeCommand(append([]string{"ltv", "payback", "--gross-margin-pct", "80"}, tc.args...)...)
		if err == nil || !strings.Contains(err.Error(), tc.want) {
			t.Errorf("%v: err = %v, want %q", tc.args, err, tc.want)
			continue
		}
		if code := exitCodeForError(err); code != ExitValidation {
			t.Errorf("%v: exit %d", tc.args, code)
		}
		if hintFor(err) == "" {
			t.Errorf("%v: no hint", tc.args)
		}
		if reqs := srv.seen(); len(reqs) != 0 {
			t.Errorf("%v: sent %+v", tc.args, reqs)
		}
	}
}

func TestLtvPaybackNoteSaysWhoseFiguresTheyAre(t *testing.T) {
	fitted := ltvPaybackNote([]byte(`{"data":[],"total":{"main":null},"learning":{"status":"fitted","reason":null,
		"backtest":{"track_record":"Forecasts were within 6%."}}}`))
	if !strings.Contains(fitted, "fitted model's forecasts") || !strings.Contains(fitted, "Track record: Forecasts were within 6%.") {
		t.Errorf("fitted note = %q", fitted)
	}
	none := ltvPaybackNote([]byte(`{"data":[],"total":{"main":null},"learning":{"status":"none","reason":"x"}}`))
	if !strings.Contains(none, "p202 ltv payback refit") {
		t.Errorf("none note = %q", none)
	}
}

func TestLtvPaybackNoteSaysHowTheSharedBenchmarkWasUsed(t *testing.T) {
	note := ltvPaybackNote([]byte(`{"data":[],"total":{"main":null},"learning":{"status":"fitted","reason":null,
		"shared_benchmark":{"state":"shown","sentence":"The shared benchmark (all businesses, 2026-H1) gives median churn of 11% at the first renewal."}}}`))
	if !strings.Contains(note, "The shared benchmark (all businesses, 2026-H1) gives median churn of 11% at the first renewal.") {
		t.Errorf("note = %q", note)
	}
	off := ltvPaybackNote([]byte(`{"data":[],"total":{"main":null},"learning":{"status":"fitted","reason":null,"shared_benchmark":null}}`))
	if strings.Contains(off, "benchmark") {
		t.Errorf("sharing off, note = %q", off)
	}
}

func TestLtvPaybackNoteNamesTheLastFailedFit(t *testing.T) {
	note := ltvPaybackNote([]byte(`{"data":[],"total":{"main":null},"learning":{"status":"fitted","reason":null,
		"last_failure":{"message":"Last fit failed: a database read failed.","reason":"a database read failed.",
		"at":1795132800,"failures":2,"next_attempt_at":1795140000}}}`))
	if !strings.Contains(note, "Last fit failed: a database read failed. The maintenance tries again from 2026-11-20 02:00 UTC.") {
		t.Errorf("note = %q", note)
	}
}

func TestLtvPaybackRefitWhileAnotherRunsSaysToSendItAgain(t *testing.T) {
	newLtvServer(t, func(ltvRequest) (int, string) {
		return 409, `{"error":true,"status":409,"message":"A fit of this account's payback model, started by the hourly maintenance at 2026-11-20 00:00:00 UTC, is still running.","details":{"running_by":"maintenance","running_since":1795132800}}`
	})
	stdout, _, err := executeCommand("ltv", "payback", "refit")
	if err == nil {
		t.Fatal("want the 409 back")
	}
	if !strings.Contains(err.Error(), "still running") {
		t.Errorf("err = %v", err)
	}
	if hint := hintFor(err); !strings.Contains(hint, "p202 ltv payback refit") {
		t.Errorf("hint = %q", hint)
	}
	if code := exitCodeForError(err); code == 0 {
		t.Errorf("exit 0 on a refused refit")
	}
	if strings.TrimSpace(stdout) != "" {
		t.Errorf("stdout = %q", stdout)
	}
}

func TestLtvPaybackRefitPostsAnEmptyBody(t *testing.T) {
	srv := newLtvServer(t, func(ltvRequest) (int, string) {
		return 200, `{"data":{"status":"fitted","currency":"USD","fitted_at":1795132800,"fit_seconds":2.1,
			"churn_model":{"chosen":"sbg","reason":"It forecast better."},"backtest":{"track_record":"Within 6%."}}}`
	})
	stdout, stderr, err := executeCommand("ltv", "payback", "refit")
	if err != nil {
		t.Fatalf("refit: %v", err)
	}
	req := srv.only(t)
	if req.Method != "POST" || req.Path != "/reports/payback/learning" {
		t.Fatalf("request = %s %s", req.Method, req.Path)
	}
	if strings.TrimSpace(req.Body) != "{}" {
		t.Errorf("body = %q, want {}", req.Body)
	}
	if !strings.Contains(stdout, "fitted") {
		t.Errorf("stdout = %q", stdout)
	}
	if !strings.Contains(stderr, "Churn model: sbg. It forecast better.") || !strings.Contains(stderr, "Track record: Within 6%.") {
		t.Errorf("stderr = %q", stderr)
	}
}

func TestLtvPaybackRefitFailureIsTheServers(t *testing.T) {
	newLtvServer(t, func(ltvRequest) (int, string) {
		return 500, `{"error":true,"status":500,"message":"Internal server error"}`
	})
	stdout, _, err := executeCommand("ltv", "payback", "refit")
	if err == nil {
		t.Fatal("want the 500 back")
	}
	if code := exitCodeForError(err); code == 0 {
		t.Errorf("exit 0 on a failed refit")
	}
	if strings.TrimSpace(stdout) != "" {
		t.Errorf("stdout = %q", stdout)
	}
}

func TestLtvPaybackNoteSaysWhenTheFitReadASample(t *testing.T) {
	sampled := ltvPaybackNote([]byte(`{"data":[],"total":{"main":null},"learning":{"status":"fitted","reason":null,
		"counts":{"monthly":30000,"sampled_share":0.4}}}`))
	if !strings.Contains(sampled, "fitted on 40% of its customers") || !strings.Contains(sampled, "can differ from a fit on every customer") {
		t.Errorf("sampled note = %q", sampled)
	}
	for _, body := range []string{
		`{"data":[],"total":{"main":null},"learning":{"status":"fitted","reason":null,"counts":{"monthly":10,"sampled_share":1}}}`,
		`{"data":[],"total":{"main":null},"learning":{"status":"fitted","reason":null,"counts":{"monthly":10}}}`,
		`{"data":[],"total":{"main":null},"learning":{"status":"fitted","reason":null}}`,
	} {
		if note := ltvPaybackNote([]byte(body)); strings.Contains(note, "%") || strings.Contains(note, "sample") {
			t.Errorf("every customer read, note = %q", note)
		}
	}
}
