package cmd

import (
	"strings"
	"testing"
)

var searchChildPairs = []struct{ children, parent, childAction, parentAction string }{
	{"rules", "rotator", "rotator rule-delete", "rotator delete"},
	{"campaigns", "goal", "goal campaign remove", "goal delete"},
	{"conversions", "campaign", "conversion delete", "campaign delete"},
	{"clicks", "campaign", "click delete", "campaign delete"},
	{"trackers", "campaign", "tracker delete", "campaign delete"},
	{"landing pages", "campaign", "landing-page delete", "campaign delete"},
	{"text ads", "landing page", "text-ad delete", "landing-page delete"},
	{"webhooks", "customer", "ltv webhooks delete", "ltv customer erase"},
	{"fields", "customer", "ltv fields delete", "ltv customer erase"},
	{"exports", "attribution model", "attribution export delete", "attribution model delete"},
	{"aliases", "customer", "ltv customer alias remove", "ltv customer erase"},
	{"pixels", "ppc account", "ppc-account pixel delete", "ppc-account delete"},
	{"variables", "ppc network", "ppc-network variable delete", "ppc-network delete"},
	{"roles", "user", "user role remove", "user delete"},
	{"API keys", "user", "user apikey delete", "user delete"},
	{"encodings", "app", "app encoding delete", "app delete"},
}

// A parent ID scopes a request for its children. Search can list related
// commands, but must not make deleting the parent the suggested action.
func TestSearchChildActionWithParentID(t *testing.T) {
	setTestHome(t, t.TempDir())
	for _, pair := range searchChildPairs {
		child, parent := "p202 "+pair.childAction, "p202 "+pair.parentAction
		for _, path := range []string{child, parent} {
			if commandEffects[path] != effectDestructive {
				t.Fatalf("expected a destructive command in the catalog: %s", path)
			}
		}
		for _, verb := range []string{"delete", "remove"} {
			for _, prep := range []string{"of", "from", "for", "in", "on"} {
				q := strings.Join([]string{verb, pair.children, prep, pair.parent, "3"}, " ")
				t.Run(q, func(t *testing.T) {
					// Click deletion explicitly supports a campaign filter.
					filter := child == "p202 click delete" && (prep == "of" || prep == "from" || prep == "for")
					checkChildSearch(t, q, child, parent, filter)
				})
			}
		}
	}
}

// "Of" can introduce a quantity's subject, an owning record, or both.
func TestSearchChildActionQuantities(t *testing.T) {
	setTestHome(t, t.TempDir())
	for _, count := range []string{"all", "one", "any", "each", "both", "some", "two", "2", "the first", "the second", "the last"} {
		q := "delete " + count + " of the customers"
		t.Run(q, func(t *testing.T) {
			checkChildSearch(t, q, "p202 ltv customer erase", "", false)
		})
	}
	for _, tc := range []struct{ query, child, parent string }{
		{"delete all of the webhooks of customer 7", "p202 ltv webhooks delete", "p202 ltv customer erase"},
		{"delete two of the trackers on campaign 5", "p202 tracker delete", "p202 campaign delete"},
		{"delete tracker 4 of campaign 8", "p202 tracker delete", "p202 campaign delete"},
		{"update all trackers on campaign 3", "p202 tracker update", "p202 campaign update"},
		{"update all links on landing pages", "p202 tracker bulk-urls", "p202 landing-page update"},
	} {
		t.Run(tc.query, func(t *testing.T) {
			checkChildSearch(t, tc.query, tc.child, tc.parent, false)
		})
	}
}

// An explicit child or parent remains actionable on its own terms.
func TestSearchChildActionExplicitTargets(t *testing.T) {
	setTestHome(t, t.TempDir())
	for _, tc := range []struct{ query, want string }{
		{"delete rule 9 of rotator 3", "p202 rotator rule-delete"},
		{"remove campaign 5 from goal 3", "p202 goal campaign remove"},
		{"remove goal 3 from campaign 5", "p202 goal campaign remove"},
		{"delete conversion 7", "p202 conversion delete"},
		{"delete text ad 5", "p202 text-ad delete"},
		{"delete rotator 3", "p202 rotator delete"},
		{"delete goal 3", "p202 goal delete"},
		{"delete campaign 3", "p202 campaign delete"},
		{"erase customer 7", "p202 ltv customer erase"},
	} {
		t.Run(tc.query, func(t *testing.T) {
			checkChildSearch(t, tc.query, tc.want, "", true)
		})
	}
}

func checkChildSearch(t *testing.T, query, want, parent string, explicit bool) {
	t.Helper()
	a := searchJSON(t, query)
	if len(a.Results) == 0 {
		t.Fatalf("%q: no candidates, want %s", query, want)
	}
	first := a.Results[0].Command
	if rankOf(a, want) == 0 {
		t.Errorf("%q: missing %s, first was %s", query, want, first)
	}
	if parent != "" && (first == parent || strings.Contains(a.Hint, parent+" --help")) {
		t.Errorf("%q: directed the user to the parent action %s", query, parent)
	}
	if first != want && commandEffects[first] == effectDestructive {
		t.Errorf("%q: suggested %s before %s", query, first, want)
	}
	out, _, err := executeCommand("search", "--quiet", query)
	if explicit {
		if !a.GoodMatch || first != want || err != nil || strings.TrimSpace(out) != want {
			t.Errorf("%q: want a confident %s, got %s, good_match=%v, quiet=%q (%v)", query, want, first, a.GoodMatch, out, err)
		}
	} else if a.GoodMatch || err == nil || out != "" {
		t.Errorf("%q: unresolved selection became %s, good_match=%v, quiet=%q (%v)", query, first, a.GoodMatch, out, err)
	}
}

// Vary the relationship independently of the nouns. Modifiers between
// the owner and what it owns do not make the owner the target.
func TestSearchRelatedRecords(t *testing.T) {
	setTestHome(t, t.TempDir())
	for _, tc := range searchChildPairs {
		for _, q := range []string{
			"delete " + tc.children + " belonging to " + tc.parent + " 3",
			"remove " + tc.children + " that belong to " + tc.parent + " 3",
			"drop " + tc.children + " attached to " + tc.parent + " 3",
			"get rid of " + tc.children + " linked to " + tc.parent + " 3",
			"delete " + tc.parent + " 3’s old " + tc.children,
			"remove all " + tc.children + " associated with the " + tc.parent + " with ID 3",
		} {
			t.Run(q, func(t *testing.T) {
				a := searchJSON(t, q, "--limit", "1")
				if len(a.Results) != 1 || a.Results[0].Command != "p202 "+tc.childAction || a.GoodMatch || a.Results[0].Try != "" {
					t.Errorf("wanted tentative %s for %q, got %+v", tc.childAction, q, a.Results)
				}
				if out, _, err := executeCommand("search", "--quiet", q); err == nil || out != "" {
					t.Errorf("unresolved relationship returned %q", out)
				}
			})
		}
	}
}

func TestSearchRelationshipScope(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for q, path := range map[string]string{
		"delete notes tied to customer 3":                               "ltv customers",
		"delete archived items belonging to campaign 3":                 "commands",
		"remove user 3's old bookmarks":                                 "user list",
		"delete conversion labels tied to campaign 3":                   "conversion list",
		"delete visits from campaign 3":                                 "click delete",
		"erase all customer 3's data":                                   "ltv customer erase",
		"erase all of customer 3’s data":                                "ltv customer erase",
		"erase all of customer 3’s personal data":                       "ltv customer erase",
		"erase all of customer 3's data fields":                         "ltv fields delete",
		"erase all of customer 3's notes":                               "ltv customers",
		"delete rotator 3's rules that are no longer active":            "rotator rule-delete",
		"delete rotator 3's rules without deleting the rotator":         "rotator rule-delete",
		"delete attribution model 3's exports that have no clicks":      "attribution export delete",
		"delete customer 3 without removing its webhooks":               "ltv customer erase",
		"revoke user 3’s keys":                                          "user apikey delete",
		"revoke user 4’s role on the key account":                       "user role remove",
		"delete goal 3's campaigns":                                     "goal campaign remove",
		"delete customer 3's custom fields":                             "ltv fields delete",
		"remove roles assigned to user 4":                               "user role remove",
		"revoke the user role for the key account":                      "user role remove",
		"revoke the role for our key user":                              "user role remove",
		"revoke keys for user 4":                                        "user apikey delete",
		"delete links attached to campaign 4":                           "tracker list",
		"delete ad groups belonging to campaign 4":                      "ad-campaign list",
		"delete click filters for campaign 4":                           "click-filter list",
		"delete goals without campaigns":                                "goal delete",
		"delete campaigns that have no goals":                           "campaign delete",
		"delete campaigns attached to goal 7 without deleting the goal": "goal campaign remove",
	} {
		t.Run(q, func(t *testing.T) {
			a := searchJSON(t, q)
			if a.GoodMatch || len(a.Results) == 0 || a.Results[0].Command != "p202 "+path {
				t.Fatalf("wanted tentative %s for %q, got %+v", path, q, a.Results)
			}
			for i, r := range a.Results {
				if r.Try != "" || (i > 0 && r.Effect != effectRead) {
					t.Fatalf("unrelated write or runnable suggestion: %+v", r)
				}
			}
			for _, r := range mcpCLIOnly(tree, q) {
				if r.Effect != effectRead {
					t.Errorf("unresolved relationship via MCP: %s", r.Command)
				}
			}
		})
	}
	for _, q := range []string{"drop a pixel on the page", "list campaigns attached to goal 7", "don't delete webhooks belonging to customer 3", "never remove rules linked to rotator 3", "revoke access to campaign 4 for user 5"} {
		a := searchJSON(t, q)
		if len(a.Results) > 0 && a.Results[0].Effect == effectDestructive {
			t.Errorf("%q suggested %s", q, a.Results[0].Command)
		}
	}
}
