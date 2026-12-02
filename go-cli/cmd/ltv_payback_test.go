package cmd

import (
	"strings"
	"testing"
)

const ltvPaybackAnswer = `{"data":[
 {"id":10,"name":"Search","spend":3000,"new_customers":20,"cac":150,"payback_months":4.2,"cash_payback_months":4.0,
  "ltv":2400,"ltv_cac":16,"payback_mark":"ok","ltv_cac_mark":"ok","measured":{"basis":"source"}},
 {"id":20,"name":"Social","spend":1000,"new_customers":2,"cac":500,"payback_months":14.1,"cash_payback_months":14.1,
  "ltv":2400,"ltv_cac":4.8,"payback_mark":"warn","ltv_cac_mark":"ok","measured":{"basis":"account"}}],
 "total":{"main":"paid","paid":{"payback_months":5.3,"ltv_cac":12.6},"blended":{"payback_months":7.5,"ltv_cac":8.4}},
 "by":"ppc_network","currency":"USD","truncated":false,"limit":50,"offset":0}`

func TestLtvPaybackSendsWhatTheServerReads(t *testing.T) {
	srv := newLtvServer(t, func(ltvRequest) (int, string) { return 200, ltvPaybackAnswer })
	stdout, stderr, err := executeCommand("ltv", "payback", "--gross-margin-pct", "80", "--by", "campaign",
		"--period", "last30", "--other-spend", "12000.5", "--annual-discount-pct", "15", "--horizon-months", "36",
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
		"annual_discount_pct": "15", "horizon_months": "36", "limit": "20", "offset": "40"}
	for k, v := range want {
		if q.Get(k) != v {
			t.Errorf("%s = %q, want %q (query %s)", k, q.Get(k), v, req.RawQuery)
		}
	}
	if len(q) != len(want) {
		t.Errorf("query = %s, want only %v", req.RawQuery, want)
	}
	for _, col := range []string{"Search", "Social", "payback_months", "ltv_cac"} {
		if !strings.Contains(strings.ToLower(stdout), strings.ToLower(col)) {
			t.Errorf("table lacks %q:\n%s", col, stdout)
		}
	}
	if !strings.Contains(stderr, "Account (paid): payback 5.3 months, LTV:CAC 12.6.") ||
		!strings.Contains(stderr, "1 source(s) listed have fewer than 20 paying customers") {
		t.Errorf("stderr note = %q", stderr)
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
		{[]string{}, "--gross-margin-pct is required"},
		{[]string{"--gross-margin-pct", "0"}, "above 0"},
		{[]string{"--gross-margin-pct", "100.5"}, "at most 100"},
		{[]string{"--gross-margin-pct", "80abc"}, "plain number"},
		{[]string{"--gross-margin-pct", "-5"}, "plain number"},
		{[]string{"--gross-margin-pct", "80%"}, "plain number"},
		{[]string{"--gross-margin-pct", "1e2"}, "plain number"},
		{[]string{"--gross-margin-pct", "80", "--annual-discount-pct", "95"}, "at most 90"},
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
