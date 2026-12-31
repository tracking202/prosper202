package cmd

import (
	"strings"
	"testing"
)

// Discovery should still work when there is no definite selection.
// Quiet callers and MCP must not treat a candidate as an order.
func TestSearchSelectionGuidance(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for _, tc := range []struct {
		query, path string
		bulk        bool
	}{
		{"delete all trackers", "p202 tracker delete", true},
		{"delete inactive campaigns", "p202 campaign delete", true},
		{"erase all data for customer 12", "p202 ltv customer erase", true},
		{"gdpr erase customer 12", "p202 ltv customer erase", true},
		{"delete all test clicks", "p202 click delete", true},
		{"update two users", "p202 user update", false},
		{"apply staged changes 3 and 4", "p202 change apply", false},
		{"discard the staged changes", "p202 change discard", false},
		{"delete the first two staged changes", "p202 change discard", false},
	} {
		t.Run(tc.query, func(t *testing.T) {
			a := searchJSON(t, tc.query, "--limit", "1")
			if a.GoodMatch || len(a.Results) != 1 || a.Results[0].Command != tc.path || a.Results[0].Try != "" || len(a.Steps) != 0 {
				t.Fatalf("expected only a tentative %s, got good_match=%v, results=%+v", tc.path, a.GoodMatch, a.Results)
			}
			if !strings.Contains(a.Hint, tc.path+" --help") || strings.Contains(a.Hint, "--ids") != tc.bulk {
				t.Errorf("missing selection guidance: %q", a.Hint)
			}
			if out, _, err := executeCommand("search", "--quiet", tc.query); err == nil || out != "" {
				t.Errorf("quiet mode accepted an unresolved selection: %q", out)
			}
			for _, r := range mcpCLIOnly(tree, tc.query) {
				if r.Command == tc.path || r.Effect == effectDestructive {
					t.Errorf("unresolved action offered via MCP: %s", r.Command)
				}
			}
		})
	}
}

func TestSearchUnresolvedStepOutput(t *testing.T) {
	setTestHome(t, t.TempDir())
	q := "pause ad campaign 12 and lower its budget"
	a := searchJSON(t, q)
	if len(a.Steps) != 2 {
		t.Fatalf("expected two steps, got %d", len(a.Steps))
	}
	for _, step := range a.Steps {
		if step.Results == nil {
			t.Errorf("null results for %q", step.Part)
		}
	}
	var out strings.Builder
	writeSearchResults(&out, []searchResult{{Command: "p202 change list", Effect: effectRead}}, "")
	if strings.Contains(out.String(), "matched:") {
		t.Errorf("printed an empty reason: %s", out.String())
	}
}

func assertSelectionNeeded(t *testing.T, q string, a searchAnswer, path string) {
	t.Helper()
	if a.GoodMatch || quietRefusal(a) == "" || len(a.Results) == 0 || a.Results[0].Command != path ||
		a.Results[0].Try != "" || !strings.Contains(a.Hint, path+" --help") {
		t.Errorf("%s: expected %s first with selection guidance, got good_match=%v, results=%+v", q, path, a.GoodMatch, a.Results)
	}
}

func TestSearchDoesNotPresentListAsGroupUpdate(t *testing.T) {
	setTestHome(t, t.TempDir())
	for _, query := range []string{"update all webhooks", "update every webhook", "update all saved postbacks", "update every saved postback"} {
		a := searchJSON(t, query)
		if a.GoodMatch || quietRefusal(a) == "" {
			t.Errorf("%s confirmed %s", query, a.Results[0].Command)
		}
	}
}

// A condition on a set of records never changes the resource being edited.
func TestSearchSelectionKeepsParentOutOfTheTarget(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for q, path := range map[string]string{
		"delete all clicks for customer 12":        "p202 click delete",
		"delete click 42 from campaign 7":          "p202 click delete",
		"delete campaigns by user 7":               "p202 campaign delete",
		"delete all landing pages for campaign 7":  "p202 landing-page delete",
		"delete all customers for company 4":       "p202 ltv customer erase",
		"delete all trackers with no clicks":       "p202 tracker delete",
		"update all trackers for campaign 7":       "p202 tracker update",
		"update two saved postbacks":               "p202 conversion saved-postback update",
		"update saved postbacks 3 and 4":           "p202 conversion saved-postback update",
		"delete all my saved postbacks":            "p202 conversion saved-postback delete",
		"delete staged changes for campaign 7":     "p202 change discard",
		"apply staged changes from yesterday":      "p202 change apply",
		"discard the staged change for campaign 7": "p202 change discard",
	} {
		t.Run(q, func(t *testing.T) {
			a := searchJSON(t, q)
			assertSelectionNeeded(t, q, a, path)
			for _, r := range mcpCLIOnly(tree, q) {
				if r.Effect != effectRead {
					t.Errorf("MCP suggested %s", r.Command)
				}
			}
		})
	}
}

func TestSearchUnderstandsASingleClickAddressFilter(t *testing.T) {
	setTestHome(t, t.TempDir())
	q := "delete clicks from 192.0.2.17"
	a := searchJSON(t, q)
	if !a.GoodMatch || len(a.Results) == 0 || a.Results[0].Command != "p202 click delete" {
		t.Errorf("lost a supported single filter: %+v", a.Results)
	}
	if !multipleRecordIDs("delete clicks from 192.0.2.17 and 198.51.100.18", "p202 click delete") ||
		!multipleRecordIDs("update users 12 and 17", "p202 user update") {
		t.Error("two separate identifiers counted as one")
	}
}

func TestSearchQualifiedSelectionDiscovery(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for query, want := range map[string]string{
		"discard change chg_12":                              "p202 change discard",
		"apply change chg_0123456789abcdef":                  "p202 change apply",
		"discard staged change abc":                          "p202 change discard",
		"discard the change i staged yesterday":              "p202 change discard",
		"apply changes staged by user 4":                     "p202 change apply",
		"discard changes, not chg_4":                         "p202 change discard",
		"apply all changes but not chg_4":                    "p202 change apply",
		"delete trackers, not campaigns":                     "p202 tracker delete",
		"delete tracker 9, not campaign 9":                   "p202 tracker delete",
		"delete trackers, not campaigns, with no clicks":     "p202 tracker delete",
		"delete campaigns with no clicks and no conversions": "p202 campaign delete",
		"remove click filter for 192.0.2.4":                  "p202 click-filter list remove",
		"revoke keys for user 4":                             "p202 user apikey delete",
		"change all campaigns":                               "p202 campaign update",
		"change two trackers":                                "p202 tracker update",
	} {
		t.Run(query, func(t *testing.T) {
			for _, limit := range []string{"1", "5"} {
				a := searchJSON(t, query, "--limit", limit)
				if a.GoodMatch || len(a.Results) == 0 || a.Results[0].Command != want || a.Hint == "" {
					t.Errorf("wanted a tentative %s, got %+v", want, a.Results)
				}
				for _, r := range a.Results {
					if r.Try != "" || (r.Command != want && r.Effect == effectDestructive) {
						t.Errorf("unexpected alternative %s or runnable line %q", r.Command, r.Try)
					}
				}
			}
			if out, _, err := executeCommand("search", "--quiet", query); err == nil || out != "" {
				t.Errorf("quiet mode returned %q", out)
			}
			for _, r := range mcpCLIOnly(tree, query) {
				if r.Effect != effectRead {
					t.Errorf("MCP offered %s", r.Command)
				}
			}
		})
	}
}

func TestSearchUnsupportedGroupChangeSuggestsInspection(t *testing.T) {
	setTestHome(t, t.TempDir())
	for noun, path := range map[string]string{
		"webhook":    "p202 ltv webhooks list",
		"click":      "p202 click list",
		"conversion": "p202 conversion list",
	} {
		for _, q := range []string{"change all " + noun + "s", "change every " + noun, "change two " + noun + "s"} {
			a := searchJSON(t, q, "--limit", "1")
			if len(a.Results) != 1 || a.Results[0].Command != path || a.Results[0].Try != "" || a.GoodMatch || !strings.Contains(a.Hint, "inspect") {
				t.Errorf("%s: wanted a tentative lookup, got %+v with hint %q", q, a.Results, a.Hint)
			}
		}
	}
}

func TestSearchKeepsConversionIdentifiersDistinct(t *testing.T) {
	setTestHome(t, t.TempDir())
	for query, want := range map[string]string{
		"delete conversions on the subids in my file": "p202 conversion delete-subids",
		"delete conversions of subid 12":              "p202 conversion delete-subids",
		"delete conversions from upload 12":           "p202 conversion undo-upload",
		"delete conversions of campaign 12":           "p202 conversion delete",
	} {
		a := searchJSON(t, query, "--limit", "1")
		if len(a.Results) != 1 || a.Results[0].Command != want {
			t.Errorf("%s: expected %s, got %+v", query, want, a.Results)
		}
	}
}
