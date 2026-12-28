package cmd

import "testing"

func TestSearchDatedFilterSpellings(t *testing.T) {
	setTestHome(t, t.TempDir())
	for _, value := range []string{
		"2026/12/01", "2026.12.01", "2026-12-1", "1.12.2026", "12-01-2026", "01.12", "09:30",
	} {
		for _, separator := range []string{" ", ", "} {
			q := "show clicks for campaign 4" + separator + value
			t.Run(q, func(t *testing.T) {
				if a := searchJSON(t, q); rankOf(a, "p202 click list") == 0 {
					t.Errorf("missing click list in %v", a.Results)
				}
			})
		}
		for _, prefix := range []string{"delete tracker ", "update user 7, ", "show campaign ID ", "record a conversion for click ID "} {
			searchFails(t, prefix+value)
		}
		searchFails(t, "delete campaign 4 and "+value+" clicks")
	}
	for q, cmd := range map[string]string{
		"summary for campaign 4 12/1":                "report summary",
		"timeseries for campaign 4 12/1":             "report timeseries",
		"show me campaign 4 numbers 2026-12-01":      "report summary",
		"update cpc for campaign 4, 01.12.2026":      "click update-cpc",
		"record a conversion for click 5 2026/12/01": "conversion create",
		"record ad spend for ppc account 3 12/1":     "spend import",
	} {
		t.Run(q, func(t *testing.T) {
			if a := searchJSON(t, q); rankOf(a, "p202 "+cmd) == 0 {
				t.Errorf("missing %s in %v", cmd, a.Results)
			}
		})
	}
}

func TestSearchExportThenExplicitAction(t *testing.T) {
	setTestHome(t, t.TempDir())
	for prefix, want := range map[string]string{
		"export clicks":                      "click list",
		"export conversions":                 "conversion list",
		"export clicks for campaign 4, 12/1": "click list",
	} {
		t.Run(prefix, func(t *testing.T) {
			query := prefix + " then delete tracker 9"
			a := searchJSON(t, query)
			if len(a.Steps) != 2 {
				t.Fatalf("expected 2 steps, got %v", a.Steps)
			}
			for i, path := range []string{want, "tracker delete"} {
				s := a.Steps[i]
				if len(s.Results) == 0 || s.Results[0].Command != "p202 "+path {
					t.Errorf("expected %s in step %d, got %+v", path, i+1, s)
				}
			}
		})
	}
	for _, q := range []string{
		"export clicks once I approve then delete tracker 9",
		"export clicks then delete it",
		"export clicks then delete tracker 0",
		"export clicks then delete tracker 9 and 0",
		"export clicks then do not delete tracker 9",
	} {
		t.Run(q, func(t *testing.T) {
			a := runSearch(buildCommandTree(rootCmd), []string{q}, 5)
			for _, s := range a.Steps {
				if s.GoodMatch && len(s.Results) > 0 && s.Results[0].Effect == effectDestructive {
					t.Errorf("unexpected confident action in %+v", s)
				}
			}
			if out, _, err := executeCommand("search", "--quiet", q); err == nil || out != "" {
				t.Errorf("quiet accepted %q", out)
			}
		})
	}
}

func TestSearchReportAndSpendFilters(t *testing.T) {
	setTestHome(t, t.TempDir())
	for query, want := range map[string]string{
		"upload spend 2026-12-01 for ppc account 3":    "spend import",
		"record ad spend 12/1 for ppc account 3":       "spend import",
		"import spend 12/1 to 12/25 for ppc account 3": "spend import",
		"show me campaign 4 numbers 12/1":              "report summary",
		"show campaign 4 numbers weekly":               "report summary",
		"record ad spend for ppc account 3 12/1":       "spend import",
		"import spend for ppc account 3 2026-12-01":    "spend import",
		"upload spend for ppc account 3 12/1":          "spend import",
	} {
		t.Run(query, func(t *testing.T) {
			a := searchJSON(t, query, "--limit", "1")
			if a.GoodMatch || len(a.Results) != 1 || a.Results[0].Command != "p202 "+want || a.Results[0].Try != "" {
				t.Fatalf("expected %s with no invented arguments, got %+v", want, a)
			}
			if out, _, err := executeCommand("search", "--quiet", query); err == nil || out != "" {
				t.Errorf("unexpected quiet answer %q", out)
			}
		})
	}
	for q, want := range map[string]string{"show campaign 4": "campaign get", "show ppc account 3": "ppc-account get"} {
		if a := searchJSON(t, q); rankOf(a, "p202 "+want) != 1 {
			t.Errorf("unexpected lookup %+v", a)
		}
	}
}

func TestSearchExportAndLookupStayReadOnly(t *testing.T) {
	setTestHome(t, t.TempDir())
	for _, export := range []string{"export conversions", "export conversions for campaign 4"} {
		t.Run(export, func(t *testing.T) {
			a := searchJSON(t, export+" then show tracker 9")
			if len(a.Steps) != 2 || a.Steps[0].Part != export {
				t.Fatalf("expected the original export followed by a lookup, got %+v", a.Steps)
			}
			for i, path := range []string{"p202 conversion list", "p202 tracker get"} {
				step := a.Steps[i]
				if step.Intent != intentRead || len(step.Results) == 0 || step.Results[0].Command != path || step.Results[0].Effect != effectRead {
					t.Errorf("expected read-only %s, got %+v", path, step)
				}
			}
		})
	}
}

func TestCampaignNumbersKeepTheRequestedGrouping(t *testing.T) {
	setTestHome(t, t.TempDir())
	for query, want := range map[string]string{
		"show campaign 4 numbers by country":      "p202 report breakdown --breakdown country",
		"show campaign 4 numbers by device":       "p202 report breakdown --breakdown device",
		"show campaign 4 numbers by country 12/1": "p202 report breakdown --breakdown country",
		"show campaign 4 numbers per day":         "p202 report timeseries --group-by campaign",
		"show campaign 4 numbers over time":       "p202 report timeseries --group-by campaign",
	} {
		t.Run(query, func(t *testing.T) {
			a := searchJSON(t, query, "--limit", "1")
			if !a.GoodMatch || len(a.Results) != 1 || a.Results[0].Try != want {
				t.Fatalf("expected %s, got %+v", want, a)
			}
		})
	}
}
