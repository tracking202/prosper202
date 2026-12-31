package cmd

import (
	"strings"
	"testing"
)

// The second number identifies a field's new value. It never changes
// which record is being updated, even when that field names a command.
func TestSearchUpdatesTheOwnerOfAField(t *testing.T) {
	setTestHome(t, t.TempDir())
	for _, tc := range []struct{ owner, field, path string }{
		{"tracker", "campaign", "tracker update"},
		{"tracker", "landing page", "tracker update"},
		{"tracker", "rotator", "tracker update"},
		{"tracker", "text ad", "tracker update"},
		{"tracker", "PPC account", "tracker update"},
		{"text ad", "campaign", "text-ad update"},
		{"text ad", "landing page", "text-ad update"},
		{"landing page", "campaign", "landing-page update"},
		{"campaign", "attribution model", "campaign update"},
		{"PPC account", "PPC network", "ppc-account update"},
		{"destination", "campaign", "destination update"},
	} {
		for _, q := range []string{
			"update " + tc.owner + " 4 " + tc.field + " to 7",
			"update " + tc.owner + " 4's " + tc.field + " to 7",
			"update " + tc.field + " of " + tc.owner + " 4 to 7",
			"update the " + tc.field + " on the " + tc.owner + " 4 to 7",
			"update " + tc.owner + " 4 " + tc.field + " ID to 7",
			"update " + tc.owner + " 4 " + tc.field + " 7",
			"change " + tc.owner + " 4 " + tc.field + " to 7",
			"set " + tc.field + " of " + tc.owner + " 4 to 7",
		} {
			t.Run(q, func(t *testing.T) {
				a := searchJSON(t, q, "--limit", "1")
				if len(a.Results) != 1 || a.Results[0].Command != "p202 "+tc.path {
					t.Fatalf("want %s, got %+v", tc.path, a.Results)
				}
			})
		}
	}
}

func TestSearchNestedRecordEdits(t *testing.T) {
	setTestHome(t, t.TempDir())
	for query, want := range map[string]string{
		"update campaign 4’s URL to https://example.com/landing-page": "campaign update",
		"update the campaign for tracker ID 4 to 7":                   "tracker update",
		"update tracker 4 campaign to 0":                              "tracker update",
		"update tracker 4 campaign: 0":                                "tracker update",
		"set campaign 7 for tracker 4":                                "tracker update",
		"set campaign 4 category to 7":                                "campaign update",
		"update campaign 4's category":                                "campaign update",
		"set tracker 4 click cpc to 0.75":                             "tracker update",
		"update landing page 4 link to https://example.com/a":         "landing-page update",
		"update campaign 4's link":                                    "campaign update",
		"update link of campaign 4 to https://example.com/goal":       "campaign update",
		"update campaign 4's link to https://example.com/user":        "campaign update",
		"update rotator 3 rule 4":                                     "rotator rule-update",
		"update rule 4 of rotator 3":                                  "rotator rule-update",
		"update rotator 3's rule 4":                                   "rotator rule-update",
		"update all links on landing pages":                           "tracker bulk-urls",
		"update all trackers for campaign 3":                          "tracker update",
	} {
		t.Run(query, func(t *testing.T) {
			a := searchJSON(t, query, "--limit", "1")
			if len(a.Results) != 1 || a.Results[0].Command != "p202 "+want {
				t.Errorf("want %s, got %+v", want, a.Results)
			}
		})
	}
}

func TestSearchRemovalScope(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for q, want := range map[string]string{
		"remove user 5 from role 2":                "user role remove",
		"remove the user 5 from the role 2":        "user role remove",
		"remove customer 3 from webhook 2":         "ltv webhooks list",
		"remove rotator 3 from rule 2":             "rotator get",
		"remove campaign 3 from rotator 2":         "rotator get",
		"remove campaigns from redirector 2":       "rotator get",
		"remove the landing page 9 from rotator 2": "rotator get",
		"remove campaign 3 from rotator 2 rule 6":  "rotator get",
		"remove campaign 3 from rule 6":            "rotator get",
		"delete campaign 3 from rotator 2":         "rotator get",
		"remove app 3 from encoding 2":             "app encoding list",
	} {
		t.Run(q, func(t *testing.T) {
			a := searchJSON(t, q)
			if a.GoodMatch || len(a.Results) == 0 || a.Results[0].Command != "p202 "+want || a.Results[0].Try != "" {
				t.Fatalf("wanted a tentative %s, got %+v", want, a.Results)
			}
			for _, r := range mcpCLIOnly(tree, q) {
				if r.Effect != effectRead {
					t.Errorf("offered %s", r.Command)
				}
			}
			if out, _, err := executeCommand("search", "--quiet", q); err == nil || out != "" {
				t.Errorf("quiet accepted %q", out)
			}
		})
	}
}

func TestSearchCutoffDateIsNotAListOfIDs(t *testing.T) {
	setTestHome(t, t.TempDir())
	setSearchClock(t, 2026, 12, 26)
	const retention = "p202 system retention delete-before"
	for _, cutoff := range []string{"2026-12-01", "December 1 2026", "2024-02-29"} {
		q := "delete clicks before " + cutoff
		a := searchJSON(t, q)
		if !a.GoodMatch || len(a.Results) == 0 || a.Results[0].Command != retention {
			t.Errorf("%q lost the retention order: %+v", q, a.Results)
		}
	}
	for _, q := range []string{"delete clicks before 2027-01-01", "delete clicks before 2026-02-30", "delete clicks before 2026-12-01 for campaign 3", "do not delete clicks before 2026-12-01"} {
		out, _, _ := executeCommand("search", "--quiet", q)
		if strings.TrimSpace(out) == retention {
			t.Errorf("accepted %q", q)
		}
	}
}

// A follow-up may edit the single record just fetched. A list or a
// different prior record cannot supply the ID for a field assignment.
func TestSearchFieldUpdateSequence(t *testing.T) {
	setTestHome(t, t.TempDir())
	for q, want := range map[string]string{
		"show tracker 4 then update its campaign to 7":          "p202 tracker update",
		"show text ad 4 then update its landing page to 7":      "p202 text-ad update",
		"list trackers then update its campaign to 7":           "",
		"show user 4 then update its campaign to 7":             "",
		"show tracker 4 then update its campaign to 7 and 8":    "",
		"show tracker 4 then update its campaign to -7 please":  "",
		"show tracker 4 then update its campaign to 7.5 please": "",
		"show tracker 4 then update its campaign to 7,8":        "",
	} {
		t.Run(q, func(t *testing.T) {
			a := searchJSON(t, q)
			if len(a.Steps) < 2 {
				t.Fatalf("missing steps: %+v", a)
			}
			s := a.Steps[1]
			if want != "" && (!s.GoodMatch || len(s.Results) == 0 || s.Results[0].Command != want) {
				t.Errorf("expected %s, got %+v", want, s)
			} else if want == "" && (s.GoodMatch || len(s.Results) != 0) {
				t.Errorf("unexpected update: %+v", s)
			}
		})
	}
}

func TestSearchFieldValueIsNotAnotherIDList(t *testing.T) {
	setTestHome(t, t.TempDir())
	for _, value := range []string{"-7", "7.50", "7 and 8", "7 OR 8", "7, 8", "7,8", "7 & 8", "7 8", "7.5 please", "-7 for me", "7 and 8 please", "7.50, thanks"} {
		q := "update tracker 4 campaign to " + value
		if out, _, err := executeCommand("search", "--quiet", q); err == nil || out != "" {
			t.Errorf("%q should not confirm %q", q, out)
		}
	}
}

// A fixed goal value belongs to the goal. A command whose description
// mentions that value cannot be substituted for the update.
func TestSearchSetAmountOnOneRecord(t *testing.T) {
	setTestHome(t, t.TempDir())
	for _, tc := range []struct{ owner, field, path string }{
		{"campaign", "payout", "campaign update"},
		{"tracker", "cpc", "tracker update"},
		{"tracker", "cpa", "tracker update"},
		{"tracker", "cost", "tracker update"},
		{"goal", "value", "goal update"},
	} {
		for _, amount := range []string{"0", "2.75", "12.50"} {
			for _, q := range []string{
				"set " + tc.owner + " 8: " + amount + " " + tc.field,
				"set " + tc.owner + " 8 " + amount + " " + tc.field,
				"set " + tc.owner + " 8 " + tc.field + " to " + amount,
				"set " + tc.field + " of " + tc.owner + " 8 " + amount,
			} {
				t.Run(q, func(t *testing.T) {
					a := searchJSON(t, q, "--limit", "1")
					if len(a.Results) != 1 || a.Results[0].Command != "p202 "+tc.path {
						t.Errorf("want %s, got %+v", tc.path, a.Results)
					}
				})
			}
		}
	}
	for _, q := range []string{"set goal 0 value to 2.75", "set campaign 0 2.75 payout", "set tracker -8 cpc to 2.75"} {
		if out, _, err := executeCommand("search", "--quiet", q); err == nil || out != "" {
			t.Errorf("offered a write on a malformed record for %s", q)
		}
	}
}
