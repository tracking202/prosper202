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
		{"show clicks from 192.0.2.4", "click get"},
		{"show clicks from 12/25", "click get"},
		{"show clicks from 2026-12-25", "click get"},
		{"show campaigns with 0 clicks", "campaign list"},
		{"show conversions under 1.50", "conversion get"},
	} {
		t.Run(tc.query, func(t *testing.T) {
			a := searchJSON(t, tc.query)
			if len(a.Results) == 0 || a.Results[0].Command != "p202 "+tc.command || !a.GoodMatch {
				t.Errorf("expected a confident %s, got good_match=%v, results=%+v", tc.command, a.GoodMatch, a.Results)
			}
		})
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
