package cmd

import (
	"strings"
	"testing"
)

// A parent ID scopes a request for its children. Search can list related
// commands, but must not make deleting the parent the suggested action.
func TestSearchChildActionWithParentID(t *testing.T) {
	setTestHome(t, t.TempDir())
	for _, pair := range []struct{ children, parent, childAction, parentAction string }{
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
	} {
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
