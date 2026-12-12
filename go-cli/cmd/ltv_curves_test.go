package cmd

import (
	"strings"
	"testing"
)

const ltvCurvesCohortAnswer = `{"data":[
 {"cohort":"2026-09","customers":40,"months_observed":2,"active":[40,30,26],"retention":[1,0.75,0.65],
  "revenue":[2000,1500,1300],"revenue_per_customer":120,
  "projected_retention":[{"month":1,"retention":0.75},{"month":12,"retention":0.41}],
  "months_active":[{"months":12,"expected":6.1,"low":5,"high":7.2},{"months":36,"expected":11.4,"low":8,"high":15}],
  "ltv":[{"months":12,"expected":305,"low":250,"high":360},{"months":24,"expected":480,"low":390,"high":600},
         {"months":36,"expected":570,"low":400,"high":750}]}],
 "total":{"customers":40,"cohorts":1,"revenue_per_active_month":50,"other_currency_events":0,
  "ltv":[{"months":36,"expected":570,"low":400,"high":750}],"trend":{"direction":"better","month":3,"p_value":0.012}},
 "window":{"settled_through":"2026-11","maturing_months":0},"settings":{"gross_margin_pct":80.5,"value_basis":"gross_profit"},
 "by":"cohort","currency":"USD","truncated":true,"limit":1,"offset":0}`

func TestLtvCurvesSendsWhatTheServerReads(t *testing.T) {
	srv := newLtvServer(t, func(ltvRequest) (int, string) { return 200, ltvCurvesCohortAnswer })
	stdout, stderr, err := executeCommand("ltv", "curves", "--months", "36", "--gross-margin-pct", "80.5",
		"--discount-rate-pct", "0", "--limit", "1", "--offset", "3")
	if err != nil {
		t.Fatalf("ltv curves: %v", err)
	}
	req := srv.only(t)
	if req.Method != "GET" || req.Path != "/reports/cohort-curves" {
		t.Fatalf("request = %s %s", req.Method, req.Path)
	}
	q := queryOf(t, req.RawQuery)
	want := map[string]string{"months": "36", "gross_margin_pct": "80.5", "discount_rate_pct": "0", "limit": "1", "offset": "3"}
	for k, v := range want {
		if q.Get(k) != v {
			t.Errorf("%s = %q, want %q (query %s)", k, q.Get(k), v, req.RawQuery)
		}
	}
	if len(q) != len(want) {
		t.Errorf("query = %s, want only %v", req.RawQuery, want)
	}
	for _, cell := range []string{"2026-09", "0.65", "0.41", "11.4", "305", "480", "570"} {
		if !strings.Contains(stdout, cell) {
			t.Errorf("table lacks %q:\n%s", cell, stdout)
		}
	}
	if !strings.Contains(stdout, "GROSS_PROFIT_36") && !strings.Contains(stdout, "gross_profit_36") {
		t.Errorf("a margin given does not name the money columns gross profit:\n%s", stdout)
	}
	if !strings.Contains(stderr, "All cohorts: 40 customers in 1 cohorts; 36-month gross profit per customer 570 USD (likely 400 to 750).") ||
		!strings.Contains(stderr, "Newer cohorts retain better than older ones at month 3 (p = 0.012).") ||
		strings.Contains(stderr, "not profit") {
		t.Errorf("stderr note = %q", stderr)
	}
}

func TestLtvCurvesWithoutAMarginCallsTheValuesRevenue(t *testing.T) {
	answer := `{"data":[{"cohort":"2026-07","customers":40,"months_observed":4,"months_maturing":2,"active":[40,31,28],
  "retention":[1,0.775,0.7],"revenue":[2000,1500,1300,600,200],"few_customers":false,
  "projected_retention":[{"month":12,"retention":0.4}],"months_active":[{"months":36,"expected":12}],
  "ltv":[{"months":12,"expected":300},{"months":24,"expected":450},{"months":36,"expected":540,"low":480,"high":600}]}],
 "total":{"customers":40,"cohorts":1,"refunded_customers":3,"ltv":[{"months":36,"expected":540,"low":480,"high":600}],
  "trend":{"direction":"flat","month":1,"p_value":0.41}},
 "window":{"settled_through":"2026-09","maturing_months":2},"settings":{"gross_margin_pct":null,"value_basis":"revenue"},
 "by":"cohort","currency":"USD","truncated":false,"limit":60,"offset":0}`
	newLtvServer(t, func(ltvRequest) (int, string) { return 200, answer })
	stdout, stderr, err := executeCommand("ltv", "curves")
	if err != nil {
		t.Fatalf("ltv curves: %v", err)
	}
	lower := strings.ToLower(stdout)
	if !strings.Contains(lower, "revenue_36") || strings.Contains(lower, "ltv_36") || !strings.Contains(lower, "months_maturing") {
		t.Errorf("table columns:\n%s", stdout)
	}
	for _, want := range []string{
		"36-month revenue per customer 540 USD (likely 480 to 600).",
		"This is revenue, not profit: --gross-margin-pct gives gross profit.",
		"can go 3 months between payments, so retention is counted through 2026-09.",
		"3 customers refunded in full are left out.",
		"No clear change between newer and older cohorts at month 1 (p = 0.41).",
	} {
		if !strings.Contains(stderr, want) {
			t.Errorf("stderr note lacks %q: %q", want, stderr)
		}
	}
}

func TestLtvCurvesBySourceShowsTheSourceColumns(t *testing.T) {
	answer := `{"data":[{"id":7,"name":"Search","customers":12,"cohorts":5,"few_customers":true,
		"revenue_per_active_month":40,"projected_retention":[{"month":12,"retention":0.3}],
		"months_active":[{"months":36,"expected":9.5,"low":6,"high":13}],"ltv":null}],
		"total":{"customers":12,"cohorts":5,"problems":["No revenue in the account's currency in the last 12 complete months."]},
		"by":"campaign","currency":"USD","truncated":false,"limit":10,"offset":0}`
	srv := newLtvServer(t, func(ltvRequest) (int, string) { return 200, answer })
	stdout, stderr, err := executeCommand("ltv", "curves", "--by", "campaign")
	if err != nil {
		t.Fatalf("ltv curves --by campaign: %v", err)
	}
	if q := queryOf(t, srv.only(t).RawQuery); q.Get("by") != "campaign" {
		t.Errorf("by = %q", q.Get("by"))
	}
	for _, cell := range []string{"Search", "true", "9.5"} {
		if !strings.Contains(stdout, cell) {
			t.Errorf("table lacks %q:\n%s", cell, stdout)
		}
	}
	if strings.Contains(strings.ToLower(stdout), "months_observed") {
		t.Errorf("a source table shows cohort columns:\n%s", stdout)
	}
	if !strings.Contains(stderr, "No revenue in the account's currency") {
		t.Errorf("stderr note = %q", stderr)
	}
}

func TestLtvCurvesJSONKeepsTheAnswerAndPrintsNoNote(t *testing.T) {
	newLtvServer(t, func(ltvRequest) (int, string) { return 200, ltvCurvesCohortAnswer })
	stdout, stderr, err := executeCommand("ltv", "curves", "--json")
	if err != nil {
		t.Fatalf("ltv curves --json: %v", err)
	}
	for _, key := range []string{`"low"`, `"active"`, `"trend"`} {
		if !strings.Contains(stdout, key) {
			t.Errorf("--json dropped %s:\n%s", key, stdout)
		}
	}
	if strings.Contains(stderr, "All cohorts") {
		t.Errorf("--json printed the people note: %q", stderr)
	}
}

func TestLtvCurvesRefusesWhatTheServerWouldBeforeAnyRequest(t *testing.T) {
	cases := []struct {
		args []string
		want string
	}{
		{[]string{"--by", "keyword"}, "--by must be one of"},
		{[]string{"--months", "1"}, "2 to 60"},
		{[]string{"--months", "61"}, "2 to 60"},
		{[]string{"--months", "12.5"}, "2 to 60"},
		{[]string{"--gross-margin-pct", "0"}, "above 0"},
		{[]string{"--gross-margin-pct", "100.5"}, "at most 100"},
		{[]string{"--gross-margin-pct", "80%"}, "plain number"},
		{[]string{"--gross-margin-pct", "-5"}, "plain number"},
		{[]string{"--gross-margin-pct", "1e2"}, "plain number"},
		{[]string{"--discount-rate-pct", "51"}, "at most 50"},
		{[]string{"--limit", "61"}, "1 to 60"},
		{[]string{"--by", "campaign", "--limit", "51"}, "1 to 50"},
		{[]string{"--limit", "0"}, "--limit must be"},
		{[]string{"--offset", "-1"}, "--offset must be"},
	}
	for _, tc := range cases {
		srv := newLtvServer(t, nil)
		stdout, _, err := executeCommand(append([]string{"ltv", "curves"}, tc.args...)...)
		if err == nil || !strings.Contains(err.Error(), tc.want) {
			t.Errorf("%v: err = %v, want it to mention %q", tc.args, err, tc.want)
			continue
		}
		if code := exitCodeForError(err); code != ExitValidation {
			t.Errorf("%v: exit %d, want %d", tc.args, code, ExitValidation)
		}
		if hintFor(err) == "" {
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

func TestLtvCurvesOnAnOlderServerNamesTheVersion(t *testing.T) {
	newLtvServer(t, func(ltvRequest) (int, string) {
		return 404, `{"error":true,"message":"Not found","status":404}`
	})
	_, _, err := executeCommand("ltv", "curves")
	if err == nil {
		t.Fatal("want an error for a 404")
	}
	if !strings.Contains(hintFor(err), "1.9.81") {
		t.Errorf("hint = %q, want it to name 1.9.81", hintFor(err))
	}
}

func TestLtvCurvesMarksACohortOfFewCustomers(t *testing.T) {
	answer := `{"data":[{"cohort":"2026-10","customers":1,"months_observed":1,"active":[1,0],"retention":[1,0],
  "revenue":[50,0],"revenue_per_customer":50,"few_customers":true,"projected_retention":null,"months_active":null,"ltv":null}],
 "total":{"customers":6,"cohorts":6,"trend":null,
  "problems":["Too few customers to compare newer cohorts with older ones: a comparison needs 30 or more customers in each of at least 4 cohorts."]},
 "by":"cohort","currency":"USD","truncated":false,"limit":60,"offset":0}`
	newLtvServer(t, func(ltvRequest) (int, string) { return 200, answer })
	stdout, stderr, err := executeCommand("ltv", "curves")
	if err != nil {
		t.Fatalf("ltv curves: %v", err)
	}
	if !strings.Contains(stdout, "few_customers") || !strings.Contains(stdout, "true") {
		t.Errorf("table does not mark the cohort:\n%s", stdout)
	}
	if strings.Contains(stderr, "retain") || !strings.Contains(stderr, "Too few customers to compare") {
		t.Errorf("stderr note = %q", stderr)
	}
}
