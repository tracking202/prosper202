package cmd

import (
	"strings"
	"testing"
)

// These ordinary values all left the requested command discoverable in
// 1.9.81 (cef7014a). Keep a filtered deletion tentative even at limit one.
func TestSearchValuesOutsideTheRecordID(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for _, tc := range []struct {
		query, command string
	}{
		{"update campaign 4 payout to 12.50", "campaign update"},
		{"update tracker 4 cpc to 0.25", "tracker update"},
		{"update goal 4 value to 0.25", "goal update"},
		{"update campaign 44 payout to 0", "campaign update"},
		{"update campaign 4 payout to -2.50", "campaign update"},
		{"update tracker 4 cost to 0.10", "tracker update"},
		{"show clicks from 192.0.2.4", "click list"},
		{"show clicks from 12/25", "click list"},
		{"show clicks from 2026-12-25", "click list"},
		{"show campaigns with 0 clicks", "campaign list"},
		{"show conversions under 1.50", "conversion list"},
		{"show clicks 2026-12-01 to 2026-12-25", "click list"},
		{"latest clicks 2026-12-01", "click list"},
		{"what were my clicks 2026-12-01", "click list"},
		{"daily clicks 12/25", "report timeseries"},
		{"list conversions 2026-12-01", "conversion list"},
		{"list clicks 12/25", "click list"},
		{"show clicks 12/24/2026", "click list"},
		{"show clicks 12/25-12/26", "click list"},
		{"show campaign 4 2026-12-01", "campaign get"},
		{"export clicks 2026-12-01 to 2026-12-02", "click list"},
		{"top 10 campaigns 2026-12", "report breakdown"},
		{"record a conversion 12.50 for click 5", "conversion create"},
		{"record a conversion for click 5 12.50", "conversion create"},
		{"record 49.99 purchase for customer 3", "ltv revenue record"},
		{"record revenue for customer 3 49.99", "ltv revenue record"},
		{"create campaign 2.0", "campaign create"},
		{"change cpc of tracker 4 0.25", "tracker update"},
		{"set tracker\u00a04\u20090.25 cpc", "tracker update"},
		{"change goal 4 0.25 value", "goal update"},
		{"update campaign 4 0 payout", "campaign update"},
		{"send event 12.50", "event send"},
		{"create landing page 2.0", "landing-page create"},
		{"send lead event 12.50 for click 9", "event send"},
		{"record purchase for customer 3 12.50", "ltv revenue record"},
		{"send event 12.50 for click 3 then show campaigns", "event send"},
		{"update payout of campaign 8 0", "campaign update"},
		{"add user 3 to role 4", "user role assign"},
		{"add role 4 to user 3", "user role assign"},
	} {
		t.Run(tc.query, func(t *testing.T) {
			a := searchJSON(t, tc.query)
			if len(a.Results) == 0 || a.Results[0].Command != "p202 "+tc.command || !a.GoodMatch {
				t.Errorf("expected a confident %s, got good_match=%v, results=%+v", tc.command, a.GoodMatch, a.Results)
			}
		})
	}
	// The right command, but no confident answer: 1.9.81 isn't sure of "set cpc" either.
	if a := searchJSON(t, "set cpc of tracker 4 0.25"); rankOf(a, "p202 tracker update") != 1 {
		t.Errorf("set cpc of tracker 4 0.25: tracker update is not first in %v", a.Results)
	}
	// A lookup may outrank the update, but 1.9.81 still lists the write.
	for _, q := range []string{"set campaign 4: 12.50 payout", "set\u2003campaign 4:\u00a012.50 payout"} {
		if a := searchJSON(t, q); rankOf(a, "p202 campaign update") == 0 {
			t.Errorf("%s: campaign update absent from %v", q, a.Results)
		}
	}
	for q, path := range map[string]string{
		"delete campaigns with 0 clicks":                         "campaign delete",
		"delete trackers with cpc 0.25":                          "tracker delete",
		"delete conversions with 0 revenue":                      "conversion delete",
		"remove the click filter for 192.0.2.4":                  "click-filter list remove",
		"delete click filter 192.0.2.4":                          "click-filter list remove",
		"remove click-filter 192.0.2.4":                          "click-filter list remove",
		"remove click filter for 192.0.2.4 please":               "click-filter list remove",
		"please remove the click-filter entry for 198.51.100.18": "click-filter list remove",
		"remove click filter for 2001:db8::4":                    "click-filter list remove",
	} {
		t.Run(q, func(t *testing.T) {
			a := searchJSON(t, q, "--limit", "1")
			if len(a.Results) != 1 || a.Results[0].Command != "p202 "+path || a.Results[0].Try != "" || a.GoodMatch || !strings.Contains(a.Hint, path+" --help") {
				t.Errorf("expected a tentative %s with selection guidance, got %+v", path, a)
			}
			if out, _, err := executeCommand("search", "--quiet", q); err == nil || out != "" {
				t.Errorf("quiet accepted unresolved selection: %q", out)
			}
			if got := mcpCLIOnly(tree, q); len(got) > 0 {
				t.Errorf("MCP offered an unresolved selection: %+v", got)
			}
		})
	}
}

// These date-like names and reporting periods all returned candidates in
// 1.9.81. A report may rank a collection ahead of a single-record lookup.
func TestSearchDatesInNamesAndReports(t *testing.T) {
	setTestHome(t, t.TempDir())
	for q, command := range map[string]string{
		"create campaign 2026-12":                "campaign create",
		"add landing page 2026-12-25":            "landing-page create",
		"new text ad 2026-12":                    "text-ad create",
		"create conversion 2026-12-25":           "conversion create",
		"send lead event 2026-12-01 for click 9": "event send",
		"list trackers 12/25":                    "tracker list",
		"show campaigns 12/25":                   "campaign list",
		"list goals 12/25":                       "goal list",
		"export goals 12/25":                     "goal get",
		"top 10 campaigns 12/25":                 "report breakdown",
	} {
		t.Run(q, func(t *testing.T) {
			a := searchJSON(t, q)
			if rankOf(a, "p202 "+command) == 0 {
				t.Errorf("expected %s among %v", command, a.Results)
			}
		})
	}
}

// Malformed IDs must not become valid orders after punctuation is stripped.
// Check both sides of a list and a bad ID followed by a legitimate amount.
func TestSearchRejectsMalformedSelectionsBeforeRanking(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for _, q := range []string{
		"delete campaign 0", "delete tracker 01", "delete tracker #0", "delete user id 0", "delete API key 0",
		"show user .5", "delete tracker -.25", "delete campaigns 1 and 0.25 please",
		"remove click filter for 999.0.2.4", "delete click filter for 0",
		"delete tracker 7 and 0", "delete campaigns 1 and 2.5", "delete campaigns 7, -8",
		"delete tracker 0 and 7", "delete trackers 7 and -8", "delete tracker 3.5 with 0 clicks",
		"update campaign -4 payout to 12.50", "update tracker ID 4.2 cpc to 0.25",
		"delete click 7 from campaign -3", "remove campaign 3.5 from goal 2",
		"show landing page 12/5", "show user -7 then update it",
		"delete click 1/2", "delete clicks 7 0", "delete tracker 7 2.5", "show tracker ID 2026-12-25",
		"delete campaign 2026-12-01", "remove click 12/25", "update clicks 1/2",
		"update users 7,0", "update users 7 , 0", "update users 7 & 2.5", "update users 7 or 2.5",
		"update users 7,\u00a00", "update users 7\u2009and\u00a02.5", "delete\u00a0user\u2009-3",
		"record 12.50 revenue for click 0", "record conversion 9.99 for click 1.5",
		"create campaign 2.0 for user 0", "create campaign ID 0", "add campaign -3",
		"set campaign 0 12.50 payout", "set campaign 4, 12.50", "update campaign 4 #0",
		"update tracker 0 campaign to 7",
		"update users 7 0", "delete users 7 and 0 with no clicks", "delete campaigns 1 and 2.5 with no clicks",
		"update tracker: 0", "update tracker ID: 0", "update tracker 4 ID: 0",
		"update user 7 0", "update user 7 0.2", "update tracker 7 0.2",
		"add user 0 to role 4", "add role 0 to user 3", "add user 3 to role 0", "add role 4 to user 0",
		"add campaign 0 to goal 3", "add user 0.25 to role 4",
		"show campaign 12/25", "list campaigns ID 12/25", "show users 7 12/5",
		"update user 7, id 12/1", "update user 7, ID 2026-12-01", "delete tracker 7, ID: 0",
		"show users 7, 12/5", "show user ID 12-1", "show clicks for campaign 4, 0",
		"delete campaign 4, 2026-12-01", "delete campaign 4 and 12/25", "delete campaigns 7, 12-1",
		"update cpc for campaign 0, 12/1", "update cpc for campaign ID 2026-12-01",
		"record a conversion for click 0, 12/25", "record a conversion for click 1.5 2026-12-01",
		"record a conversion for click 5, 0.25", "record a conversion for click 5, -2",
		"import spend for ppc account ID 12/1", "reevaluate goal 0 12/25",
		"show campaigns by ID 12/1", "show stats by campaign id 12/1",
		"show clicks for campaign #12/1", "show campaign 4 and 0.5 with no clicks",
		"delete campaign 4 and 12/1 clicks", "delete clicks by campaign 12/1",
		"update tracker 4 12/1 report", "show stats by campaign 0 12/1",
		"send event 2026-12-01 for click 0", "create campaign ID 2026-12",
	} {
		t.Run(q, func(t *testing.T) {
			a := runSearch(tree, []string{q}, 5)
			if a.GoodMatch || len(a.Results) > 0 {
				t.Errorf("invalid selection returned %+v", a.Results)
			}
			if out, _, err := executeCommand("search", "--quiet", q); err == nil || out != "" {
				t.Errorf("quiet accepted invalid selection: %q", out)
			}
			if got := mcpCLIOnly(tree, q); len(got) > 0 {
				t.Errorf("MCP offered an invalid selection: %+v", got)
			}
		})
	}
}

// The amount belongs to the update, even when a separate read comes first.
// A malformed ID must suppress that step without losing the independent read.
func TestSearchValueInOneStep(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for _, tc := range []struct {
		query, command string
		step           int
	}{
		{"update campaign 4 payout to 12.50 then list users", "p202 campaign update", 0},
		{"list campaigns then update tracker 4 cpc to 0.25", "p202 tracker update", 1},
		{"list campaigns then update tracker -4 cpc to 0.25", "", 1},
	} {
		t.Run(tc.query, func(t *testing.T) {
			a := searchJSON(t, tc.query)
			if len(a.Steps) != 2 || a.GoodMatch || !a.Steps[1-tc.step].GoodMatch {
				t.Fatalf("expected two steps with an independent read: %+v", a.Steps)
			}
			s := a.Steps[tc.step]
			if tc.command == "" {
				if s.GoodMatch || len(s.Results) != 0 || rankOf(a, "p202 tracker update") != 0 {
					t.Errorf("invalid ID reached an update: %+v", s)
				}
				for _, r := range mcpCLIOnly(tree, tc.query) {
					if r.Command == "p202 tracker update" {
						t.Errorf("MCP offered an invalid update")
					}
				}
			} else if !s.GoodMatch || len(s.Results) == 0 || s.Results[0].Command != tc.command {
				t.Errorf("missing update: %+v", s)
			}
		})
	}
}

// The date in a report is neither an invalid list member nor an ID for
// the next step. Check both operations even when their order is reversed.
func TestSearchDatedReadSteps(t *testing.T) {
	setTestHome(t, t.TempDir())
	for _, tc := range []struct{ query, first, second string }{
		{"show campaign 4 then show clicks for campaign 4 12/1", "campaign get", "click list"},
		{"list users then show clicks for campaign 4 2026-12-01", "user list", "click list"},
		{"show campaign 4 then 2026-12-01 clicks", "campaign get", "click list"},
		{"show tracker 7 and 12/25 clicks", "tracker get", "click list"},
		{"show campaign 4 and 12/1 conversions", "campaign get", "conversion list"},
		{"show clicks for campaign 4 12/25 then list users", "click list", "user list"},
	} {
		t.Run(tc.query, func(t *testing.T) {
			a := searchJSON(t, tc.query)
			if len(a.Steps) != 2 {
				t.Fatalf("expected two reads, got %+v", a.Steps)
			}
			for i, command := range []string{tc.first, tc.second} {
				s := a.Steps[i]
				if s.Intent != intentRead || !s.GoodMatch || len(s.Results) == 0 || s.Results[0].Command != "p202 "+command {
					t.Errorf("expected %s in step %d, got %+v", command, i+1, s)
				}
			}
		})
	}
}

// A comma before a period stays within the report or change, while the
// next request still has its own command and can be resolved separately.
func TestSearchPeriodAfterComma(t *testing.T) {
	setTestHome(t, t.TempDir())
	for _, tc := range []struct{ query, first, second string }{
		{"list users then export clicks for campaign 4, 12/25", "user list", "click list"},
		{"export clicks for campaign 4, 12/1-12/25 then show campaigns", "click list", "campaign list"},
		{"list users then show clicks for campaign 4, 12/25", "user list", "click list"},
		{"record a conversion for click 5, 12/1-12/25 then show campaigns", "conversion create", "campaign list"},
		{"update cpc for campaign 4, 2026-12-01 then show campaigns", "click update-cpc", "campaign list"},
	} {
		t.Run(tc.query, func(t *testing.T) {
			a := searchJSON(t, tc.query)
			if len(a.Steps) != 2 {
				t.Fatalf("expected two steps, got %+v", a.Steps)
			}
			for i, command := range []string{tc.first, tc.second} {
				step := a.Steps[i]
				if len(step.Results) == 0 || step.Results[0].Command != "p202 "+command {
					t.Errorf("expected %s in step %d, got %+v", command, i+1, step)
				}
			}
		})
	}
}
