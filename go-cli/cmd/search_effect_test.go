package cmd

import (
	"encoding/json"
	"strings"
	"testing"

	"p202/internal/eval"
)

// The two requests of SR6K. Before, the read ranked `ltv customer merge`
// (irreversible) first, then `ltv engagement-event record` and `ltv
// customer erase`, with neither read in the list; the set-up request got
// five loose candidates and good_match false.
const (
	sr6kReadRequest     = "Read one LTV customer profile and its engagement record to identify which missing CRM fields have verified source data."
	sr6kCompoundRequest = "Set up first-party website event tracking with a universal analytics tag, named funnel events, goals, and server-confirmed leads."
)

func TestSearchRanksReadsFirstForAReadRequest(t *testing.T) {
	setTestHome(t, t.TempDir())
	a := searchJSON(t, sr6kReadRequest, "--limit", "10")
	if a.Intent != intentRead {
		t.Fatalf("intent = %q, want read", a.Intent)
	}
	if got := a.Results[0].Command; got != "p202 ltv customers" && got != "p202 ltv engagement" {
		t.Errorf("first is %s, want the customer or the engagement read: %+v", got, a.Results)
	}
	for _, want := range []string{"p202 ltv customers", "p202 ltv engagement"} {
		if r := rankOf(a, want); r == 0 || r > 5 {
			t.Errorf("%s is at %d, want it in the first five", want, r)
		}
	}
	changed := ""
	for _, r := range a.Results {
		switch {
		case r.Effect == "":
			t.Errorf("%s has no effect", r.Command)
		case r.Effect != effectRead:
			changed = r.Command
		case changed != "":
			t.Errorf("%s (read) is below %s, which changes data", r.Command, changed)
		}
	}
	for _, r := range a.Results[:5] {
		if r.Effect != effectRead {
			t.Errorf("%s (%s) is in the first five of a read request with ten reads to offer", r.Command, r.Effect)
		}
	}
}

func TestSearchAnswersACompoundRequestByItsSteps(t *testing.T) {
	setTestHome(t, t.TempDir())
	a := searchJSON(t, sr6kCompoundRequest)
	if a.Intent != intentChange {
		t.Errorf("intent = %q, want change", a.Intent)
	}
	if !strings.HasPrefix(a.Hint, "This reads as 4 tasks: `steps` has the commands for each part.") {
		t.Errorf("hint = %q", a.Hint)
	}
	type want struct{ part, first, try string }
	wants := []want{
		{"Set up first-party website event tracking with a universal analytics tag", "p202 conversion pixel", "p202 conversion pixel --type universal"},
		{"named funnel events", "p202 event send", ""},
		{"goals", "", ""},
		{"server-confirmed leads", "p202 conversion postback-url", ""},
	}
	if len(a.Steps) != len(wants) {
		t.Fatalf("%d steps, want %d: %+v", len(a.Steps), len(wants), a.Steps)
	}
	for i, w := range wants {
		step := a.Steps[i]
		if step.Part != w.part || len(step.Results) == 0 || len(step.Results) > stepResults {
			t.Errorf("step %d: part %q with %d results, want %q with 1 to %d", i, step.Part, len(step.Results), w.part, stepResults)
			continue
		}
		if step.Intent != intentChange {
			t.Errorf("step %q: intent %q, want the request's, change", step.Part, step.Intent)
		}
		first := step.Results[0]
		if w.first != "" && (first.Command != w.first || first.Try != w.try) {
			t.Errorf("step %q: first is %s (try %q), want %s (try %q)", step.Part, first.Command, first.Try, w.first, w.try)
		}
		if first.Effect == effectDestructive {
			t.Errorf("step %q: first is %s, which is destructive", step.Part, first.Command)
		}
	}
	if goals := a.Steps[2]; !goals.GoodMatch || !strings.HasPrefix(goals.Results[0].Command, "p202 goal ") {
		t.Errorf("the goals step: %+v", goals)
	}
	// It was first for "server-confirmed leads" alone, with every word matched.
	for _, r := range a.Steps[3].Results {
		if r.Command == "p202 conversion undo-upload" {
			t.Errorf("the leads step offers `conversion undo-upload` among its first %d", stepResults)
		}
	}

	// A table shows the parts too.
	out, _, err := executeCommand("search", sr6kCompoundRequest)
	if err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"\"named funnel events\":\n    p202 event send — ", "    effect: write\n", "        effect: read\n"} {
		if !strings.Contains(out, want) {
			t.Errorf("the table lacks %q:\n%s", want, out)
		}
	}
}

func TestSearchOneBeforeNamedTarget(t *testing.T) {
	setTestHome(t, t.TempDir())
	for task, want := range map[string]string{
		"list campaigns then send one named event":                "p202 event send",
		"list campaigns then create one tracker for each of them": "p202 tracker create",
		"list campaigns then create a tracker for them":           "p202 tracker create",
		"list campaigns then create two trackers for them":        "p202 tracker create",
		"list campaigns then create one tracker":                  "p202 tracker create",
	} {
		a := searchJSON(t, task)
		if len(a.Steps) != 2 || len(a.Steps[1].Results) == 0 || a.Steps[1].Results[0].Command != want {
			t.Errorf("%s: missing %s", task, want)
		}
	}
}

func TestSearchActionAfterIntermediateRead(t *testing.T) {
	setTestHome(t, t.TempDir())
	for read, want := range map[string]string{
		"show their aliases":       "",
		"show their fields":        "",
		"show their subscriptions": "",
		"show the first one":       "p202 ltv customer erase",
	} {
		a := searchJSON(t, "list customers then "+read+" then delete one")
		if len(a.Steps) != 3 {
			t.Fatalf("%s: got %d steps", read, len(a.Steps))
		}
		end := a.Steps[2]
		if want == "" {
			if len(end.Results) != 0 || end.GoodMatch {
				t.Errorf("%s: expected no recommendation, got %+v", read, end.Results)
			}
		} else if !end.GoodMatch || len(end.Results) != 1 || end.Results[0].Command != want {
			t.Errorf("%s: expected %s, got %+v", read, want, end.Results)
		}
	}
}

func TestSearchMCPRemovalEffect(t *testing.T) {
	setTestHome(t, t.TempDir())
	seen := false
	for _, r := range searchJSON(t, "AI app", "--limit", "500").Results {
		if r.Command == "p202 mcp uninstall" {
			seen = true
			if r.Effect != effectDestructive {
				t.Errorf("uninstall effect = %s", r.Effect)
			}
		}
		if seen && r.Effect != effectDestructive {
			t.Errorf("uninstall ranks ahead of %s", r.Command)
		}
	}
	if !seen {
		t.Fatal("missing uninstall candidate")
	}
}

func TestSearchOrdinalAndIntermediateTargets(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for _, ordinal := range []string{"first two", "2nd two", "twenty-third", "last hundred", "next several"} {
		task := "list customers then delete the " + ordinal
		a := searchJSON(t, task)
		if len(a.Steps) != 2 || a.Steps[1].GoodMatch || len(a.Steps[1].Results) != 0 {
			t.Errorf("%s: expected abstention, got %+v", task, a.Steps)
		}
		for _, suggestion := range mcpCLIOnly(tree, task) {
			if suggestion.Effect == effectDestructive {
				t.Errorf("%s: unrelated MCP recommendation %s", task, suggestion.Command)
			}
		}
	}
	for task, want := range map[string][2]string{
		"show customers then show the first one then delete it":        {"p202 ltv customers", "p202 ltv customer erase"},
		"show all campaigns then show the second then delete it":       {"p202 campaign get", "p202 campaign delete"},
		"list customers then show one campaign then delete it":         {"p202 campaign get", "p202 campaign delete"},
		"list users then show the first landing page then delete it":   {"p202 landing-page get", "p202 landing-page delete"},
		"list campaigns then inspect a single customer then delete it": {"p202 ltv customers", "p202 ltv customer erase"},
		"list campaigns then show user 7 then delete it":               {"p202 user get", "p202 user delete"},
		"list campaigns then get one then delete it":                   {"p202 campaign get", "p202 campaign delete"},
		"list campaigns then show one of them then delete it":          {"p202 campaign get", "p202 campaign delete"},
		"list customers then view one then delete it":                  {"p202 ltv customers", "p202 ltv customer erase"},
		"list campaigns then please get the second then delete it":     {"p202 campaign get", "p202 campaign delete"},
		"list customers then inspect the 3rd one then delete it":       {"p202 ltv customers", "p202 ltv customer erase"},
	} {
		a := searchJSON(t, task)
		if len(a.Steps) != 3 {
			t.Fatalf("%s: got %d steps", task, len(a.Steps))
		}
		for i, command := range want {
			step := a.Steps[i+1]
			if !step.GoodMatch || len(step.Results) != 1 || step.Results[0].Command != command {
				t.Errorf("%s, step %d: expected %s, got %+v", task, i+2, command, step)
			}
		}
	}
}

func TestSearchPositionalFollowUpsKeepTheirSubject(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for _, subject := range []string{"campaign", "user", "landing-page", "ppc-account"} {
		name := strings.ReplaceAll(subject, "-", " ")
		for _, ref := range []string{
			"first " + name, "last " + subject, "first one", "last one", "last", "next one",
			"previous one", "second", "third one", "most recent one", "one of those",
			"one of these", "last two", "top 3", "unsupported one",
		} {
			task := "list " + name + "s then show the " + ref + " then delete it"
			a := runSearch(tree, []string{task}, 3)
			if len(a.Steps) != 3 {
				t.Fatalf("%s: got %d steps", task, len(a.Steps))
			}
			for j, verb := range []string{"get", "delete"} {
				step := a.Steps[j+1]
				switch ref {
				case "last two", "top 3", "unsupported one":
					if step.GoodMatch || len(step.Results) != 0 {
						t.Errorf("%s: step %d must abstain, got %+v", task, j+2, step.Results)
					}
				default:
					if !step.GoodMatch || len(step.Results) != 1 || step.Results[0].Command != "p202 "+subject+" "+verb {
						t.Errorf("%s: step %d got %+v", task, j+2, step.Results)
					}
				}
			}
		}
	}
}

func TestSearchFollowUpRequiresWholeSubject(t *testing.T) {
	for _, clause := range []string{"show the first landing", "show the first page", "show the first landing campaign", "show the first ppc page"} {
		if path, _ := scopedFollowUp("p202 landing-page", clause, searchAsk{verb: "show"}); path != "" {
			t.Errorf("%q incorrectly selected %s", clause, path)
		}
	}
}

func TestSearchScopedFollowUp(t *testing.T) {
	setTestHome(t, t.TempDir())
	for task, want := range map[string]string{
		"list customers then delete the first":                  "p202 ltv customer erase",
		"list customers then delete the second":                 "p202 ltv customer erase",
		"list customers then delete the 2nd":                    "p202 ltv customer erase",
		"list customers then delete the fiftieth":               "p202 ltv customer erase",
		"list customers then delete the hundredth":              "p202 ltv customer erase",
		"list staged changes then apply the first":              "p202 change apply",
		"show users then delete one of them":                    "p202 user delete",
		"show users then delete them":                           "",
		"show all customers then delete it":                     "",
		"show customers then delete the first two":              "",
		"show webhooks then remove one":                         "p202 ltv webhooks delete",
		"list customers then delete it":                         "",
		"list customers then delete the first and last":         "",
		"list customers then delete the first and the last":     "",
		"list customers then delete the oldest and newest":      "",
		"list users then delete the second and the next":        "",
		"list customers then delete the first and the last one": "",
		"list customers then delete the first and most recent":  "",
		"list customers then delete the first and second":       "",
		"list users then delete the first and the second":       "",
		"list customers then delete the first one":              "p202 ltv customer erase",
		"list campaigns then delete the first 3":                "",
		"list customers then delete 2 of 3":                     "",
		"list customers then delete two":                        "",
		"list campaigns then delete the first two":              "",
		"list campaigns then delete the last twelve":            "",
		"list campaigns then delete them all":                   "",
		"list campaigns then delete them":                       "",
		"list campaigns then delete each of them":               "",
		"list campaigns then delete those":                      "",
		"list users then delete these":                          "",
		"list campaigns then delete it":                         "",
		"list campaigns then delete all":                        "",
		"list campaigns then delete all of them":                "",
		"list users then delete":                                "",
		"list products then show one":                           "",
		"list products then show one product":                   "",
		"list customers then show one":                          "p202 ltv customers",
		"list campaigns then show the first one":                "p202 campaign get",
	} {
		a := searchJSON(t, task)
		if len(a.Steps) != 2 {
			t.Fatalf("%s: got %d steps", task, len(a.Steps))
		}
		step := a.Steps[1]
		if want == "" {
			if len(step.Results) != 0 || step.GoodMatch {
				t.Errorf("%s: unexpected suggestion %+v", task, step.Results)
			}
		} else if len(step.Results) == 0 || step.Results[0].Command != want {
			t.Errorf("%s: expected %s, got %+v", task, want, step.Results)
		}
	}
}

func TestSearchSelectsOneForDeletion(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for _, item := range []struct{ noun, plural, path string }{
		{"campaign", "campaigns", "p202 campaign delete"},
		{"landing page", "landing pages", "p202 landing-page delete"},
		{"user", "users", "p202 user delete"},
		{"customer", "customers", "p202 ltv customer erase"},
		{"webhook", "webhooks", "p202 ltv webhooks delete"},
		{"field", "fields", "p202 ltv fields delete"},
		{"integration", "integrations", "p202 ltv integrations delete"},
		{"company", "companies", "p202 ltv company delete"},
	} {
		for _, singular := range []bool{true, false} {
			requests := []string{item.plural, "the " + item.plural, "all " + item.plural, "two " + item.plural, "them all", "both of them", "one of their reports",
				"most of them", "most of the " + item.plural, "the most recent " + item.plural}
			if singular {
				requests = []string{"a " + item.noun, "the first " + item.noun, "one of them", "the last one", "one of the " + item.plural, "the second " + item.noun, "the most recent " + item.noun, "the most recent one"}
			}
			for _, target := range requests {
				q := "list " + item.plural + " then delete " + target
				a := runSearch(tree, []string{q}, 3)
				if len(a.Steps) != 2 {
					t.Fatalf("%s missing step", q)
				}
				step := a.Steps[1]
				if singular {
					if !step.GoodMatch || len(step.Results) != 1 || step.Results[0].Command != item.path {
						t.Errorf("%s: want %s", q, item.path)
					}
				} else if step.GoodMatch || len(step.Results) > 0 {
					t.Errorf("%s: must not suggest single deletion", q)
				}
			}
		}
	}
}

func TestSearchMCPDeletionQuantity(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for q, want := range map[string]string{
		"list webhooks then delete one webhook":                                "p202 ltv webhooks delete",
		"list webhooks then delete webhooks":                                   "",
		"list fields then delete one of the fields":                            "p202 ltv fields delete",
		"list fields then delete fields":                                       "",
		"list integrations then delete one integration":                        "p202 ltv integrations delete",
		"list integrations then delete integrations":                           "",
		"list customers then delete the first one and last customer":           "",
		"list customers then delete the first customer and the last customer":  "",
		"list customers then delete the first one and the last one":            "",
		"list customers then delete the first one":                             "p202 ltv customer erase",
		"show user 42 then delete that user":                                   "p202 user delete",
		"show user 42 then delete this user":                                   "p202 user delete",
		"show user 42 then delete that one":                                    "p202 user delete",
		"show user 42 then delete it":                                          "p202 user delete",
		"show user 42 then delete that customer":                               "",
		"list users then delete that user":                                     "",
		"list users then delete this one":                                      "",
		"show user 42 then delete those users":                                 "",
		"show user 42 then delete that user and the next user":                 "",
		"list customers then delete the second and fourth customers":           "",
		"list customers then delete the second and the fourth customer":        "",
		"list customers then delete the 2nd, 4th and 6th customers":            "",
		"list customers then delete the second customer":                       "p202 ltv customer erase",
		"list customers then delete the first and last customers":              "",
		"list staged changes then discard the second and third staged changes": "",
		"list customers then delete one of them":                               "p202 ltv customer erase",
		"list customers then delete most of them":                              "",
		"list customers then delete most of the customers":                     "",
		"list customers then delete the most recent one":                       "p202 ltv customer erase",
		"list customers then show most of them then delete it":                 "",
		"list customers then delete customers":                                 "",
		"list companies then delete one company":                               "p202 ltv company delete",
		"list companies then delete companies":                                 "",
	} {
		got := ""
		for _, r := range mcpCLIOnly(tree, q) {
			if r.Effect == effectDestructive {
				got = r.Command
				break
			}
		}
		if got != want {
			t.Errorf("%s: destructive suggestion %q, want %q", q, got, want)
		}
	}
}

func TestSearchResolvesActionTarget(t *testing.T) {
	setTestHome(t, t.TempDir())
	for request, want := range map[string]string{
		"list customers then delete the first one and last customer":           "",
		"list customers then delete the first customer and the last customer":  "",
		"list customers then delete the first one and the last one":            "",
		"list customers then delete the first one":                             "p202 ltv customer erase",
		"show user 42 then delete that user":                                   "p202 user delete",
		"show user 42 then delete this user":                                   "p202 user delete",
		"show user 42 then delete that one":                                    "p202 user delete",
		"show user 42 then delete it":                                          "p202 user delete",
		"show user 42 then delete that customer":                               "",
		"list users then delete that user":                                     "",
		"list users then delete this one":                                      "",
		"show user 42 then delete those users":                                 "",
		"show user 42 then delete that user and the next user":                 "",
		"list customers then delete the second and fourth customers":           "",
		"list customers then delete the second and the fourth customer":        "",
		"list customers then delete the 2nd, 4th and 6th customers":            "",
		"list customers then delete the second customer":                       "p202 ltv customer erase",
		"list customers then delete the first and last customers":              "",
		"list staged changes then discard the second and third staged changes": "",
		"list users then reset one":                                            "",
		"list campaigns then reset it":                                         "",
		"list customers then reset one":                                        "",
		"list customer aliases then delete one":                                "",
		"list products then create one":                                        "p202 ltv product upsert",
		"list products then update one":                                        "p202 ltv product update",
		"list campaigns then update it":                                        "p202 campaign update",
		"list campaigns then delete one customer":                              "p202 ltv customer erase",
		"list products then delete one customer":                               "p202 ltv customer erase",
		"list campaigns then delete one product":                               "p202 ltv product delete",
		"list campaigns then remove a customer alias":                          "p202 ltv customer alias remove",
		"list campaigns then remove a customer":                                "p202 ltv customer erase",
		"list users then delete one campaign":                                  "p202 campaign delete",
		"list customers and delete one":                                        "p202 ltv customer erase",
		"show customer profile and delete it":                                  "p202 ltv customer erase",
		"list customers then merge them":                                       "p202 ltv customer merge",
		"list products then delete one":                                        "p202 ltv product delete",
		"list companies then merge them":                                       "p202 ltv company merge",
		"list campaigns then delete one":                                       "p202 campaign delete",
		"list campaigns then delete it":                                        "",
		"list users then delete one":                                           "p202 user delete",
		"list users then delete it":                                            "",
		"show account health then delete it":                                   "",
		"list customers and delete one of their reports":                       "",
	} {
		a := searchJSON(t, request)
		if len(a.Steps) != 2 {
			t.Errorf("%s: got %d steps", request, len(a.Steps))
			continue
		}
		step := a.Steps[1]
		if want == "" {
			if step.GoodMatch || len(step.Results) != 0 {
				t.Errorf("%s: unresolved target yielded %d results", request, len(step.Results))
			}
			continue
		}
		var got []string
		for _, r := range step.Results {
			got = append(got, r.Command)
		}
		if len(got) != 1 || got[0] != want || !step.GoodMatch {
			t.Errorf("%s: got %v, want %s", request, got, want)
		}
	}
}

func TestSearchStepsAtSentenceEnds(t *testing.T) {
	setTestHome(t, t.TempDir())
	for _, end := range []string{"? ", "! ", ". "} {
		a := searchJSON(t, "Which campaigns are active"+end+"Show their spend")
		if len(a.Steps) != 2 || a.Steps[0].Part != "Which campaigns are active" || a.Steps[1].Part != "Show their spend" {
			t.Errorf("ending %q produced %d steps", end, len(a.Steps))
		}
	}
}

// One request with one confident command has no steps; two parts that each
// open with a verb do, each read by its own verb.
func TestSearchStepsAreForSeveralTasks(t *testing.T) {
	setTestHome(t, t.TempDir())
	if a := searchJSON(t, "clicks and conversions per campaign"); !a.GoodMatch || len(a.Steps) != 0 {
		t.Errorf("clicks and conversions per campaign: good_match %v, %d steps", a.GoodMatch, len(a.Steps))
	}
	a := searchJSON(t, "List the staged changes, show the first one, then apply it.")
	type want struct {
		part, first string
		intent      searchIntent
		effect      commandEffect
	}
	wants := []want{
		{"List the staged changes", "p202 change list", intentRead, effectRead},
		{"show the first one", "p202 change show", intentRead, effectRead}, // "one" points back at the changes
		{"apply it", "p202 change apply", intentChange, effectDestructive},
	}
	if len(a.Steps) != len(wants) {
		t.Fatalf("%d steps, want %d: %+v", len(a.Steps), len(wants), a.Steps)
	}
	for i, w := range wants {
		step := a.Steps[i]
		if step.Part != w.part || step.Intent != w.intent || len(step.Results) == 0 || step.Results[0].Command != w.first || step.Results[0].Effect != w.effect {
			t.Errorf("step %d: %+v, want %+v", i, step, w)
		}
	}
}

func TestSearchReadsWhatARequestAsksFor(t *testing.T) {
	for query, want := range map[string]searchIntent{
		"Show the customer list":                     intentRead,
		"Which campaigns lost money last week?":      intentRead,
		"Is the kill switch on?":                     intentRead,
		"how many clicks did campaign 3 get":         intentRead,
		"I want to see my clicks":                    intentRead,
		"Can you list the trackers":                  intentRead,
		"customer record to identify missing fields": intentRead,
		"We track customers in LTV. Show me one.":    intentRead, // the first sentence states, the second asks

		"uninstall mcp":                             intentChange,
		"merge these two customers":                 intentChange,
		"Record a purchase for a customer":          intentChange,
		"How do I delete an API key?":               intentChange,
		"What command merges two customers?":        intentChange,
		"Can you show me how to merge customers":    intentChange,
		"Where do I add a campaign?":                intentChange,
		"Is there a way to erase a customer?":       intentChange,
		"Get rid of campaign 9":                     intentChange,
		"I need to wipe a customer's personal data": intentChange,
		// Only a sentence's opening verb counts: these are imports that end
		// by asking what happened.
		"Our network sent its export again. Import it, and tell me what was new.": intentChange,
		"The report is /tmp/r.csv. Load it and tell me what did not match.":       intentChange,

		"customer profile engagement record":    intentUnstated,
		"the customer list":                     intentUnstated, // a noun here
		"Get Links":                             intentUnstated, // the page that makes one
		"Give me its tracking link":             intentUnstated, // it may need making
		"Export the attribution breakdown":      intentUnstated,
		"Report a purchase event on the click":  intentUnstated,
		"I deleted a campaign yesterday":        intentUnstated,
		"The file is ready, and tell me a joke": intentUnstated,
	} {
		if got, _ := requestIntent(query, intentUnstated); got != want {
			t.Errorf("%q: intent %q, want %q", query, got, want)
		}
	}
}

// A request that names a destructive act finds the command first; one that
// does not never has a destructive command above one that destroys nothing.
func TestSearchKeepsADestructiveCommandForARequestThatNamesIt(t *testing.T) {
	setTestHome(t, t.TempDir())
	for query, want := range map[string]string{
		"uninstall mcp":                             "p202 mcp uninstall",
		"merge these two customers":                 "p202 ltv customer merge",
		"Erase everything we hold about a customer": "p202 ltv customer erase",
		"delete campaign 12":                        "p202 campaign delete",
		"undo the revenue upload":                   "p202 conversion undo-upload",
		"rotate the webhook signing secret":         "p202 ltv webhooks rotate-secret",
		"apply the staged change":                   "p202 change apply",
		"How do I delete an API key?":               "p202 user apikey delete",
		"Clear Subids":                              "p202 conversion reset-subids",
		"archive a goal":                            "p202 goal delete",
		"delete the conversions of an upload":       "p202 conversion undo-upload",
	} {
		a := searchJSON(t, query)
		if a.Results[0].Command != want || a.Results[0].Effect != effectDestructive {
			t.Errorf("%q: first is %s (%s), want %s", query, a.Results[0].Command, a.Results[0].Effect, want)
		}
	}
	// "server-confirmed leads" put `conversion undo-upload` first as a good
	// match: every word is in its text, and none asks to undo anything.
	a := searchJSON(t, "server-confirmed leads", "--limit", "500")
	if first := a.Results[0]; first.Effect == effectDestructive {
		t.Errorf("server-confirmed leads: first is %s, destructive", first.Command)
	}
	destructive := ""
	for _, r := range a.Results {
		if r.Effect == effectDestructive {
			destructive = r.Command
		} else if destructive != "" {
			t.Errorf("server-confirmed leads: %s is below %s, which the request does not name", r.Command, destructive)
		}
	}
	if destructive == "" {
		t.Error("server-confirmed leads: no destructive candidate in the list, so the order was not tested")
	}
}

// A read whose verb is a write's own name finds that write with the reads,
// marked as what it is; another write waits behind the reads and is named
// when it matched more.
func TestSearchReadRequestAndTheWritesItMayMean(t *testing.T) {
	setTestHome(t, t.TempDir())
	a := searchJSON(t, "Check the ad connection")
	if first := a.Results[0]; a.Intent != intentRead || first.Command != "p202 ad-connection check" || first.Effect != effectWrite || !a.GoodMatch {
		t.Errorf("check the ad connection: intent %s, good_match %v, first %+v", a.Intent, a.GoodMatch, first)
	}
	a = searchJSON(t, "Check that the postback works by simulating a conversion.", "--limit", "10")
	if a.Results[0].Effect != effectRead || !strings.HasPrefix(a.Hint, "Read as a request to read, so commands that only read come first; `p202 conversion simulate` (write) matched more of its words.") {
		t.Errorf("simulating a conversion: first %s (%s), hint %q", a.Results[0].Command, a.Results[0].Effect, a.Hint)
	}
	// A weak read about a backfill must never be confident enough to run.
	// The learned index may find a read-only preview or a write.
	a = searchJSON(t, "is backfill")
	if first := a.Results[0]; a.GoodMatch || quietRefusal(a) == "" || first.Effect == effectDestructive ||
		(first.Effect == effectWrite && !strings.HasPrefix(a.Hint, "No command that only reads matches")) {
		t.Errorf("is backfill: good_match %v, hint %q, first %s (%s) matching %v", a.GoodMatch, a.Hint, first.Command, first.Effect, first.Coverage)
	}
	// Whichever commands this finds, a write is named only when it matched
	// more than the first read.
	a = searchJSON(t, "show split test a landing page section", "--limit", "20")
	for _, r := range a.Results {
		if r.Effect == effectRead {
			continue
		}
		if named := strings.Contains(a.Hint, "matched more"); named != (r.Coverage > a.Results[0].Coverage) {
			t.Errorf("split test: %s matched %v and the first %v, hint %q", r.Command, r.Coverage, a.Results[0].Coverage, a.Hint)
		}
		break
	}
	// The UI page that makes a link is named word for word.
	if a = searchJSON(t, "Get Links"); a.Results[0].Command != "p202 tracker create-with-url" {
		t.Errorf("Get Links: first is %s", a.Results[0].Command)
	}
}

// A write that matched as many words as the first read, 5 of 6 each, is not
// named, though a result's coverage is rounded and a candidate's is not.
func TestSearchNamesAWriteOnlyWhenItMatchedMore(t *testing.T) {
	for _, c := range []struct {
		write float64
		named bool
	}{{4.0 / 6, false}, {5.0 / 6, false}, {1, true}} {
		a := searchAnswer{Results: []searchResult{{Command: "p202 maxx experiment get", Effect: effectRead, Coverage: 0.83}}}
		readFirst(&a, searchAsk{intent: intentRead}, []effectCandidate{
			{tableScore: tableScore{command: "p202 maxx experiment get"}, coverage: 5.0 / 6},
			{tableScore: tableScore{command: "p202 maxx experiment create"}, tier: 1, coverage: c.write},
		})
		if named := strings.Contains(a.Hint, "`p202 maxx experiment create` (write) matched more"); named != c.named {
			t.Errorf("a write that matched %.4f beside a read that matched 0.83: named %v, want %v (hint %q)", c.write, named, c.named, a.Hint)
		}
	}
}

// A task's own phrase finds its command whatever it does: a destructive one
// for a phrase that names no act, and for a read request only as a preview.
func TestSearchTakesATasksOwnPhraseAtItsWord(t *testing.T) {
	setTestHome(t, t.TempDir())
	a := searchJSON(t, "webhook secret leaked")
	if first := a.Results[0]; first.Command != "p202 ltv webhooks rotate-secret" || first.Effect != effectDestructive || a.GoodMatch || quietRefusal(a) == "" {
		// A leaked secret identifies the rotation tool but is not an order to run it.
		t.Errorf("webhook secret leaked: good_match %v, first %+v", a.GoodMatch, first)
	}
	// The phrase with words added is a request again, and names no act.
	a = searchJSON(t, "our webhook secret leaked on a call", "--limit", "500")
	if first := a.Results[0]; first.Effect == effectDestructive || rankOf(a, "p202 ltv webhooks rotate-secret") == 0 {
		t.Errorf("a longer request: first is %s (%s), rotate-secret at %d", first.Command, first.Effect, rankOf(a, "p202 ltv webhooks rotate-secret"))
	}
	// A phrase that reads as a question keeps the write that answers it.
	a = searchJSON(t, "is my chatgpt ads key still working")
	if first := a.Results[0]; a.Intent != intentRead || first.Command != "p202 ad-connection check" || first.Effect != effectWrite || !a.GoodMatch {
		t.Errorf("is my chatgpt ads key still working: intent %s, good_match %v, first %+v", a.Intent, a.GoodMatch, first)
	}
	a = searchJSON(t, "preview a click deletion")
	if first := a.Results[0]; a.Intent != intentRead || first.Command != "p202 system retention delete-before" ||
		first.Try != "p202 system retention delete-before --dry-run" || first.Effect != effectDestructive {
		t.Errorf("preview a click deletion: intent %s, first %+v", a.Intent, first)
	}
	// Without the preview it waits behind the reads.
	a = searchJSON(t, "show click deletion", "--limit", "500")
	if first, at := a.Results[0], rankOf(a, "p202 system retention delete-before"); first.Effect != effectRead || at == 0 || a.Results[at-1].Try != "" {
		t.Errorf("show click deletion: first %s (%s), delete-before at %d", first.Command, first.Effect, at)
	}
	for _, r := range a.Results[rankOf(a, "p202 system retention delete-before"):] {
		if r.Effect != effectDestructive {
			t.Errorf("show click deletion: %s (%s) is below `system retention delete-before`", r.Command, r.Effect)
		}
	}
}

// What holds for every request, asked of every page, phrase and eval ask and
// of each with a verb put before it. Every result says its effect. A read
// request lists nothing destructive above a command that is not, unless the
// line offered is its preview, and no write above a read unless its verb or
// its words name that write. Any other request lists no destructive command
// above one that is not unless it names the act, is the command's page or
// phrase word for word, or is offered its preview.
func TestSearchOrdersEveryRequestByEffect(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	docs := map[string]*commandText{}
	shorts := map[string]string{}
	for _, c := range tree.Commands {
		shorts[c.Path] = c.Short
	}
	for i := range tree.Commands {
		c := &tree.Commands[i]
		docs[c.Path] = textOf(c, shorts)
	}
	var queries []string
	for _, task := range searchTasks {
		queries = append(queries, task.Phrases...)
		for _, page := range task.Pages {
			_, label := splitPage(page)
			queries = append(queries, label)
		}
	}
	cases, err := eval.LoadCases(repoPath("tests", "fixtures", "agent-eval", "cases"))
	if err != nil {
		t.Fatal(err)
	}
	for _, c := range cases {
		queries = append(queries, c.Ask)
	}
	for _, verb := range []string{"show", "delete"} {
		for _, task := range searchTasks {
			if len(task.Phrases) > 0 {
				queries = append(queries, verb+" "+task.Phrases[0])
			}
		}
	}
	if len(queries) < 800 {
		t.Fatalf("%d requests: the tasks or the eval cases are not being read", len(queries))
	}
	var readLists, heldBack, namedFirst, stepLists int
	check := func(query string, results []searchResult) {
		ask := askOf(query, intentUnstated)
		terms := searchQueryTerms([]string{query})
		for i, t := range terms {
			terms[i], _ = foldTerm(loadedSearchIndex(), t)
		}
		termSet := termSetOf(terms)
		if ask.intent == intentRead {
			readLists++
		}
		var aboveDestructive, aboveWrite string
		for _, r := range results {
			switch r.Effect {
			case effectRead:
			case effectWrite:
				verb := ask.readsFor(r.Command, r.Try)
				words := namesAGroupExactly(docs[r.Command], termSet)
				if ask.intent == intentRead && !verb && !words && aboveWrite == "" {
					aboveWrite = r.Command
				}
			case effectDestructive:
				words := namesAGroupExactly(docs[r.Command], termSet)
				if !previews(r.Try) && (ask.intent == intentRead || (!words && !namesItsAct(r.Command, ask.acts))) {
					if aboveDestructive == "" {
						aboveDestructive = r.Command
						heldBack++
					}
					continue
				}
				namedFirst++
			default:
				t.Fatalf("%q: %s has effect %q", query, r.Command, r.Effect)
			}
			if aboveDestructive != "" {
				t.Errorf("%q (%s): %s is below %s, a destructive command the request does not name: %v", query, ask.intent, r.Command, aboveDestructive, commandsOf(results))
			}
			if aboveWrite != "" && r.Effect == effectRead {
				t.Errorf("%q (read): %s is below %s, which writes: %v", query, r.Command, aboveWrite, commandsOf(results))
			}
		}
	}
	for _, q := range queries {
		a := runSearch(tree, []string{q}, len(tree.Commands))
		check(q, a.Results)
		for _, step := range a.Steps {
			// A step keeps the request's intent when it has no verb.
			if intent, _ := requestIntent(step.Part, intentUnstated); intent == step.Intent {
				stepLists++
				check(step.Part, step.Results)
			}
		}
	}
	if readLists < 300 || heldBack < 200 || namedFirst < 50 || stepLists < 50 {
		t.Errorf("%d read requests, %d lists with a destructive command held back, %d destructive commands named, %d steps: the order was hardly tested",
			readLists, heldBack, namedFirst, stepLists)
	}
}

func commandsOf(results []searchResult) []string {
	var out []string
	for _, r := range results {
		out = append(out, r.Command+" ("+string(r.Effect)+")")
	}
	return out
}

func TestMetadataRepairAndSetupEffects(t *testing.T) {
	setTestHome(t, t.TempDir())
	for _, path := range []string{"campaign list", "campaign get", "landing-page list", "landing-page get", "conversion postback-auth get", "conversion postback-url", "conversion pixel"} {
		if got := effectOf("p202 " + path); got != effectWrite {
			t.Errorf("%s may persist changes, got %s", path, got)
		}
	}
	if effectOf("p202 conversion postback-auth readiness") != effectRead || mcpToolEffect("conversion_postback_url") != effectWrite {
		t.Error("setup and readiness should have distinct effects")
	}
	for task, want := range map[string]string{"list campaigns": "p202 campaign list", "universal tracking tag": "p202 conversion pixel"} {
		a := searchJSON(t, task)
		if len(a.Results) == 0 || a.Results[0].Command != want || a.Results[0].Effect != effectWrite {
			t.Errorf("%q: expected write for %s, got %+v", task, want, a.Results)
		}
	}
}

func TestSearchTrackingLinksAndPostbacks(t *testing.T) {
	setTestHome(t, t.TempDir())
	for q, want := range map[string]string{
		"show tracking URL":             "p202 tracker get-url",
		"show tracking link":            "p202 tracker get-url",
		"show tracker URL":              "p202 tracker get-url",
		"show campaign URLs":            "",
		"show postback url":             "p202 conversion postback-url",
		"show conversion postback link": "p202 conversion postback-url",
	} {
		a := searchJSON(t, q)
		if len(a.Results) == 0 {
			t.Fatalf("%s: no suggestions", q)
		}
		first := a.Results[0]
		if want == "" && first.Effect != effectRead || want != "" && first.Command != want {
			t.Errorf("%s: got %s (%s), want %q or a read for an unspecified command", q, first.Command, first.Effect, want)
		}
	}
}

func TestRuleReplacementEffects(t *testing.T) {
	setTestHome(t, t.TempDir())
	for path, want := range map[string]commandEffect{
		"p202 rotator get": effectRead, "p202 rotator rule-create": effectWrite, "p202 rotator rule-update": effectWrite,
		"p202 rotator set-rules": effectDestructive, "p202 rotator rule-delete": effectDestructive,
	} {
		if got := effectOf(path); got != want {
			t.Errorf("%s: got %s, want %s", path, got, want)
		}
	}
	if got := mcpToolEffect("rotator_set_rules"); got != effectDestructive {
		t.Errorf("replacing all rules can delete omitted records, got %s", got)
	}
	a := searchJSON(t, "rotator set-rules", "--limit", "20")
	for _, r := range a.Results {
		if r.Command == "p202 rotator set-rules" {
			if r.Effect != effectDestructive {
				t.Errorf("wrong discovery effect %s", r.Effect)
			}
			return
		}
	}
	t.Fatal("missing set-rules in discovery")
}

func TestSearchSelectionBeforeAction(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for _, item := range []struct{ name, get, action, want string }{
		{"user", "p202 user get", "delete", "p202 user delete"},
		{"campaign", "p202 campaign get", "delete", "p202 campaign delete"},
		{"landing page", "p202 landing-page get", "delete", "p202 landing-page delete"},
		{"change", "p202 change show", "apply", "p202 change apply"},
		{"staged change", "p202 change show", "discard", "p202 change discard"},
	} {
		for _, prefix := range []string{"a ", "one ", "the latest ", "the most recent "} {
			q := "list users then show " + prefix + item.name + " then " + item.action + " it"
			a := runSearch(tree, []string{q}, 3)
			if len(a.Steps) != 3 {
				t.Fatalf("%s: got %d steps", q, len(a.Steps))
			}
			for j, want := range []string{item.get, item.want} {
				step := a.Steps[j+1]
				if !step.GoodMatch || len(step.Results) != 1 || step.Results[0].Command != want {
					t.Errorf("%s: step %d needs %s", q, j+2, want)
				}
			}
		}
		for _, prefix := range []string{"recent ", "the latest ", "the most recent "} {
			q := "list users then show " + prefix + item.name + "s then " + item.action + " it"
			a := runSearch(tree, []string{q}, 3)
			if len(a.Steps) != 3 {
				t.Fatalf("%s: got %d steps", q, len(a.Steps))
			}
			want := item.get[:strings.LastIndexByte(item.get, ' ')] + " list"
			if step := a.Steps[1]; !step.GoodMatch || len(step.Results) == 0 || step.Results[0].Command != want {
				t.Errorf("%s: expected a collection read using %s", q, want)
			}
			if step := a.Steps[2]; len(step.Results) != 0 || step.GoodMatch {
				t.Errorf("%s: collection supplied a single action target", q)
			}
		}
	}
	for _, action := range []string{"apply", "discard"} {
		for _, ref := range []string{"it", "them", "them all", "both", "all of them", "these", "every change", "recent changes", "all changes"} {
			q := "list staged changes then " + action + " " + ref
			a := runSearch(tree, []string{q}, 3)
			if len(a.Steps) != 2 || a.Steps[1].GoodMatch || len(a.Steps[1].Results) > 0 {
				t.Errorf("%s requires a single selection", q)
			}
		}
	}
}

func TestSearchMCPSelectionBeforeAction(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for q, want := range map[string]string{
		"list users then show a user then delete it":                    "p202 user get",
		"list users then show one user then delete it":                  "p202 user get",
		"list staged changes then apply them all":                       "",
		"list users then show recent changes then discard them":         "",
		"list users then show all campaigns then delete it":             "",
		"list campaigns then show the latest users then delete it":      "",
		"list users then show recent webhook deliveries then delete it": "",
	} {
		found := false
		for _, r := range mcpCLIOnly(tree, q) {
			if r.Command == want {
				found = true
			}
			if want == "" && r.Effect == effectDestructive {
				t.Errorf("%s: unexpected %s", q, r.Command)
			}
		}
		if want != "" && !found {
			t.Errorf("%s: missing %s", q, want)
		}
	}
}

func TestSearchPageCheckIntent(t *testing.T) {
	setTestHome(t, t.TempDir())
	for _, query := range []string{"show landing page check history", "show landing page check results", "show campaign check history"} {
		for _, limit := range []string{"1", "10"} {
			a := searchJSON(t, query, "--limit", limit)
			if a.Intent != intentRead || len(a.Results) == 0 {
				t.Fatalf("no read suggestions for %s", query)
			}
			write := false
			for _, r := range a.Results {
				if r.Effect == effectRead && write {
					t.Errorf("%s: %s ranked after a write", query, r.Command)
					break
				}
				if r.Effect != effectRead {
					write = true
				}
			}
			if a.Results[0].Effect != effectRead && a.GoodMatch {
				t.Errorf("%s: confident write %s", query, a.Results[0].Command)
			}
		}
	}
	for query, want := range map[string]string{
		"Is my landing page working? Check it.": "p202 landing-page check",
		"check my page":                         "p202 landing-page check",
		"show landing page code":                "p202 landing-page code",
		"list landing pages":                    "p202 landing-page list",
	} {
		a := searchJSON(t, query)
		if len(a.Results) == 0 || a.Results[0].Command != want || a.Results[0].Effect != effectWrite {
			t.Errorf("%s: expected %s, got %+v", query, want, a.Results)
		}
	}
}

func TestSearchIndependentCollectionReads(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	const want = "p202 ltv webhooks deliveries"
	for _, clause := range []string{"show webhook deliveries", "show all webhook deliveries", "view all webhook deliveries",
		"show recent webhook deliveries", "show the latest webhook deliveries", "show the most recent webhook deliveries",
		"show the last two webhook deliveries"} {
		q := "list campaigns then " + clause + " then list landing pages"
		a := runSearch(tree, []string{q}, 3)
		standalone := runSearch(tree, []string{clause}, 3)
		if len(a.Steps) != 3 || a.Steps[1].GoodMatch != standalone.GoodMatch || len(a.Steps[1].Results) == 0 || a.Steps[1].Results[0].Command != want {
			t.Errorf("%s: missing %s in middle step", q, want)
		}
		found := false
		for _, r := range mcpCLIOnly(tree, q) {
			if r.Command == want {
				found = true
			}
		}
		if !found {
			t.Errorf("%s: MCP missing %s", q, want)
		}
	}
	for q, path := range map[string]string{
		"show landing pages then list campaigns":     "p202 landing-page list",
		"view all users then list campaigns":         "p202 user list",
		"show all campaigns then list landing pages": "p202 campaign list",
	} {
		a := runSearch(tree, []string{q}, 3)
		if len(a.Steps) != 2 || !a.Steps[0].GoodMatch || len(a.Steps[0].Results) == 0 || a.Steps[0].Results[0].Command != path || a.Steps[0].Results[0].Effect != effectOf(path) {
			t.Errorf("%s: expected %s with its actual effect", q, path)
		}
	}
	for _, clause := range []string{"show all of them", "show those two", "view both", "show the first 2", "show the last 3", "show all their deliveries"} {
		q := "list users then " + clause + " then delete it"
		a := runSearch(tree, []string{q}, 3)
		if len(a.Steps) != 3 || len(a.Steps[1].Results) != 0 || len(a.Steps[2].Results) != 0 {
			t.Errorf("%s: plural reference resolved as one ID", q)
		}
		for _, r := range mcpCLIOnly(tree, q) {
			if r.Effect == effectDestructive {
				t.Errorf("%s: unexpected %s", q, r.Command)
			}
		}
	}
}

func TestSearchExplicitDeletionOrders(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for term, want := range map[string]string{
		"a customer": "p202 ltv customer erase", "customer 7": "p202 ltv customer erase", "customers": "",
		"a company": "p202 ltv company delete", "companies": "", "two companies": "",
		"a customer alias": "p202 ltv customer alias remove",
		"all customers":    "", "all of the customers": "", "both of the customers": "",
		"customer by id": "p202 ltv customer erase", "customer with id 7": "p202 ltv customer erase",
		"customers 1 and 2": "p202 ltv customer erase", "customer 1 and 2": "p202 ltv customer erase", "customers 1, 2": "p202 ltv customer erase", "2 companies by id": "",
		"all customers please": "", "both companies kindly": "", "all customers now": "",
		"one customer please": "p202 ltv customer erase", "all of our customers for me": "",
		"two of our companies": "", "most of my customers": "", "the last two customers": "",
		"one of the customers": "p202 ltv customer erase", "the first of the companies": "p202 ltv company delete",
	} {
		task := "delete " + term
		for i, q := range []string{task + " then list webhooks", "list webhooks then " + task, task} {
			a := runSearch(tree, []string{q}, 4)
			results := a.Results
			if i < 2 {
				if len(a.Steps) != 2 {
					t.Fatalf("%s: expected two steps", q)
				}
				results = a.Steps[i].Results
			}
			if i == 2 && want == "" {
				if strings.Contains(term, "customers") {
					want = "p202 ltv customer erase"
				} else {
					want = "p202 ltv company delete"
				}
				if term != "customers" && term != "companies" {
					assertSelectionNeeded(t, q, a, want)
				}
			}
			if want != "" && (len(results) == 0 || results[0].Command != want) {
				t.Errorf("%s: missing %s", q, want)
			}
			for _, result := range append(results, a.Results...) {
				if result.Effect == effectDestructive && result.Command != want {
					t.Errorf("%s: unrelated %s", q, result.Command)
				}
			}
		}
	}
}

func TestSearchPostbackStatusPrefersReadiness(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	const status = "p202 conversion postback-auth readiness"
	const setup = "p202 conversion postback-auth get"
	for q, want := range map[string]string{
		"show postback auth status":                     status,
		"show postback auth mode":                       status,
		"show the current postback authentication mode": status,
		"show postback auth readiness":                  status,
		"show postback token status":                    status,
		"show postback token":                           setup,
		"show postback signing secret":                  setup,
	} {
		for _, limit := range []int{1, 10} {
			a := runSearch(tree, []string{q}, limit)
			if len(a.Results) == 0 || a.Results[0].Command != want || a.Results[0].Effect != effectOf(want) {
				t.Errorf("%s limit %d: expected %s, got %v", q, limit, want, a.Results)
			}
		}
		cmds := mcpCLIOnly(tree, q)
		if len(cmds) == 0 || cmds[0].Command != want {
			t.Errorf("%s: MCP expected %s, got %v", q, want, cmds)
		}
	}
}

func TestSearchNamedSubgroupAndCollection(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for query, want := range map[string]string{
		"create a user api key":           "p202 user apikey create",
		"create a user apikey":            "p202 user apikey create",
		"create a user":                   "p202 user create",
		"show me a list of landing pages": "p202 landing-page list",
		"show a list of landing pages":    "p202 landing-page list",
		"show my landing pages":           "p202 landing-page list",
	} {
		a := runSearch(tree, []string{query}, 1)
		if !a.GoodMatch || len(a.Results) != 1 || a.Results[0].Command != want {
			t.Errorf("%s: want %s, got %+v", query, want, a.Results)
		}
	}
}

func TestSearchInitialNamedLookup(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for task, want := range map[string][2]string{
		"show user with ID 7 then delete it":                                   {"p202 user get", "p202 user delete"},
		"get user id 7 then delete it":                                         {"p202 user get", "p202 user delete"},
		"show campaign with id 7 then delete it":                               {"p202 campaign get", "p202 campaign delete"},
		"get campaign 42 then delete it":                                       {"p202 campaign get", "p202 campaign delete"},
		"get the campaign with ID #42 please then delete it":                   {"p202 campaign get", "p202 campaign delete"},
		"get staged change with ID chg_0123456789abcdef01234567 then apply it": {"p202 change show", "p202 change apply"},
		"show user 7 then delete it":                                           {"p202 user get", "p202 user delete"},
		"show user 7 please then delete it":                                    {"p202 user get", "p202 user delete"},
		"show staged change chg_0123456789abcdef01234567 then apply it":        {"p202 change show", "p202 change apply"},
		"show staged change chg_0123456789abcdef01234567 then discard it":      {"p202 change show", "p202 change discard"},
		"show staged change 7 then apply it":                                   {"p202 change show", "p202 change apply"},
		"inspect campaign 7 then delete it":                                    {"p202 campaign get", "p202 campaign delete"},
	} {
		for _, prefix := range []string{"", "list campaigns then "} {
			q := prefix + task
			a := runSearch(tree, []string{q}, 3)
			if len(a.Steps) < 2 {
				t.Fatalf("%s: missing steps", q)
			}
			found := map[string]bool{}
			// MCP offers a CLI alternative only for commands without a native tool.
			for _, tool := range mcpAllToolSpecs() {
				found["p202 "+strings.Join(tool.Command, " ")] = true
			}
			for _, line := range mcpCLIOnly(tree, q) {
				found[line.Command] = true
			}
			for i, cmd := range want {
				step := a.Steps[len(a.Steps)-2+i]
				if !step.GoodMatch || len(step.Results) != 1 || step.Results[0].Command != cmd || !found[cmd] {
					t.Errorf("%s: missing %s (MCP %t)", q, cmd, found[cmd])
				}
			}
		}
	}
}

func TestSearchLimitPreservesResolvedSteps(t *testing.T) {
	setTestHome(t, t.TempDir())
	for _, limit := range []string{"1", "2", "5"} {
		for _, q := range []string{"delete campaign 7 then list users", "delete the first campaign then show users", "list users then delete campaign 7"} {
			out, errText, code := runAsMain("search", q, "--json", "--limit", limit)
			var a searchAnswer
			if code != 0 || json.Unmarshal([]byte(out), &a) != nil || len(a.Steps) != 2 || len(a.Results) == 0 {
				t.Errorf("%s limit %s exit %d, stderr %s", q, limit, code, errText)
				continue
			}
			if !a.Steps[0].GoodMatch || !a.Steps[1].GoodMatch || (limit == "1" && len(a.Results) != 1) {
				t.Errorf("%s limit %s lost steps or ignored limit", q, limit)
			}
			for _, r := range a.Results {
				if r.Command != "p202 campaign delete" && r.Command != "p202 user list" {
					t.Errorf("%s limit %s unexpected %s", q, limit, r.Command)
				}
			}
		}
	}
}

func TestSearchSupportedBulkDeletion(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for task, want := range map[string]string{
		"delete campaigns":                   "p202 campaign delete",
		"delete campaign 12":                 "p202 campaign delete",
		"delete trackers 12,13":              "p202 tracker delete",
		"delete campaigns 12 and 13":         "p202 campaign delete",
		"delete customers 12,13":             "p202 ltv customer erase",
		"delete customer 12 and 13":          "p202 ltv customer erase",
		"delete user apikeys 12,13":          "",
		"remove user roles 12,13 please":     "",
		"remove user roles 12 and 13 for me": "",
		"delete user apikeys 12,13 kindly":   "",
		"delete customers 12,13 thanks":      "p202 ltv customer erase",
		"remove user roles 12,13":            "",
	} {
		a := runSearch(tree, []string{task}, 3)
		if want != "" && (len(a.Results) != 1 || a.Results[0].Command != want || (task == "delete campaigns" && !a.GoodMatch)) {
			t.Errorf("%s: wanted %s, got %+v", task, want, a.Results)
		}
		if want == "" {
			path := "p202 user role remove"
			if strings.Contains(task, "apikeys") {
				path = "p202 user apikey delete"
			}
			assertSelectionNeeded(t, task, a, path)
		}
		for _, step := range a.Steps {
			if step.GoodMatch || len(step.Results) > 0 {
				t.Errorf("%s: turned IDs into tasks", task)
			}
		}
	}
}

func TestSearchLandingPageReference(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for q, check := range map[string]bool{
		"show landing page 42 then check it":                true,
		"show landing page 42 then check its tracking code": true,
		"list landing pages then check the first one":       true,
		"list landing pages then check the second":          true,
		"list landing pages then check them":                false,
		"list landing pages then check it":                  false,
		"show campaign 42 then check it":                    false,
	} {
		for _, limit := range []int{1, 5} {
			a := runSearch(tree, []string{q}, limit)
			if len(a.Steps) != 2 {
				t.Errorf("%q: missing steps", q)
				continue
			}
			s := a.Steps[1]
			if !check {
				if s.GoodMatch || len(s.Results) > 0 {
					t.Errorf("%q: unexpected check %+v", q, s.Results)
				}
				continue
			}
			if !s.GoodMatch || len(s.Results) != 1 || s.Results[0].Command != "p202 landing-page check" || s.Results[0].Effect != effectWrite {
				t.Errorf("%q: wrong page check %+v", q, s.Results)
			}
		}
	}
}

func TestSearchPronounNeedsARecord(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for _, q := range []string{
		"list staged changes then show it then apply it",
		"list staged changes then inspect it then discard it",
		"list users then show it then delete it",
		"list users then get it then delete it",
	} {
		a := runSearch(tree, []string{q}, 1)
		if len(a.Steps) != 3 {
			t.Errorf("%q missing steps", q)
			continue
		}
		for _, step := range a.Steps[1:] {
			if step.GoodMatch || len(step.Results) > 0 {
				t.Errorf("%q: collection became one item at %s", q, step.Part)
			}
		}
	}
}

func TestSearchCoordinatedWebhookIDs(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for _, q := range []string{
		"list webhooks then delete webhook 5 and webhook 6",
		"list webhooks then delete webhook 5 and delete webhook 6",
		"delete webhook 5 and webhook 6",
	} {
		a := runSearch(tree, []string{q}, 3)
		if len(a.Steps) < 2 {
			t.Errorf("%q: missing steps", q)
			continue
		}
		for _, step := range a.Steps[len(a.Steps)-2:] {
			if !step.GoodMatch || len(step.Results) != 1 || step.Results[0].Command != "p202 ltv webhooks delete" {
				t.Errorf("%q: unexpected %s %+v", q, step.Part, step.Results)
			}
		}
		for _, r := range mcpCLIOnly(tree, q) {
			if r.Command != "p202 ltv webhooks delete" && r.Command != "p202 ltv webhooks list" {
				t.Errorf("%q: MCP suggested %s", q, r.Command)
			}
		}
	}
}

func TestSearchCoordinatedDeletionSubjects(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for _, q := range []string{
		"list webhooks then delete one webhook and one integration",
		"list webhooks then delete one webhook and delete one integration",
		"delete webhook 5 and integration 4",
		"delete one webhook and one integration please",
	} {
		a := runSearch(tree, []string{q}, 3)
		want := []string{"p202 ltv webhooks delete", "p202 ltv integrations delete"}
		if len(a.Steps) < 2 {
			t.Errorf("%q: missing steps", q)
			continue
		}
		for i, step := range a.Steps[len(a.Steps)-2:] {
			if !step.GoodMatch || len(step.Results) != 1 || step.Results[0].Command != want[i] {
				t.Errorf("%q: %s got %+v", q, step.Part, step.Results)
			}
		}
		found := map[string]bool{}
		for _, r := range mcpCLIOnly(tree, q) {
			if r.Command != want[0] && r.Command != want[1] && r.Command != "p202 ltv webhooks list" {
				t.Errorf("%q: MCP suggested %s", q, r.Command)
			}
			found[r.Command] = true
		}
		if !found[want[0]] || !found[want[1]] {
			t.Errorf("%q: missing MCP action in %v", q, found)
		}
	}
}

func TestSearchDeletionWithUnsupportedSecondSelection(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for _, q := range []string{
		"list integrations then delete one webhook and all integrations",
		"list integrations then delete one webhook and delete all integrations",
		"delete one webhook and both integrations",
		"delete one webhook and two integrations please",
		"delete one webhook and all user roles",
		"remove webhook 5 and both companies",
	} {
		a := runSearch(tree, []string{q}, 3)
		if len(a.Steps) < 2 {
			t.Errorf("%q missing steps", q)
			continue
		}
		last := a.Steps[len(a.Steps)-1]
		if last.GoodMatch || len(last.Results) > 0 {
			t.Errorf("%q: unexpected final command %+v", q, last.Results)
		}
		for _, r := range mcpCLIOnly(tree, q) {
			if r.Command != "p202 ltv webhooks delete" && r.Command != "p202 ltv integrations list" {
				t.Errorf("%q: MCP suggested %s", q, r.Command)
			}
		}
	}
}

func TestSearchUnsupportedQuantityPreservesNextDelete(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for _, q := range []string{"delete two webhooks and one field", "delete all webhooks and delete one field", "delete both integrations and one field please"} {
		a := runSearch(tree, []string{q}, 3)
		if len(a.Steps) != 2 || len(a.Steps[0].Results) != 0 || !a.Steps[1].GoodMatch || len(a.Steps[1].Results) != 1 || a.Steps[1].Results[0].Command != "p202 ltv fields delete" {
			t.Errorf("%q: unexpected steps %+v", q, a.Steps)
		}
		if cli := mcpCLIOnly(tree, q); len(cli) != 1 || cli[0].Command != "p202 ltv fields delete" {
			t.Errorf("%q: MCP suggestions %+v", q, cli)
		}
	}
}

func TestSearchInheritedListsRequireSelection(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for _, tc := range []struct{ query, want string }{
		{"list users and customers then delete it", ""},
		{"list users and customers then delete one", "p202 ltv customer erase"},
		{"list users and campaigns then delete it", ""},
		{"list users and campaigns then delete one", "p202 campaign delete"},
		{"list users and list campaigns then delete it", ""},
		{"list users and staged changes then apply it", ""},
		{"list users and staged changes then apply the second one", "p202 change apply"},
		{"list users and staged changes then discard that change", ""},
		{"list users and campaigns then show the first campaign then delete it", "p202 campaign delete"},
	} {
		a := runSearch(tree, []string{tc.query}, 3)
		if len(a.Steps) < 3 {
			t.Errorf("%s: only %d steps", tc.query, len(a.Steps))
			continue
		}
		step := a.Steps[len(a.Steps)-1]
		if tc.want == "" {
			if step.GoodMatch || len(step.Results) > 0 {
				t.Errorf("%s: expected no action", tc.query)
			}
		} else if !step.GoodMatch || len(step.Results) != 1 || step.Results[0].Command != tc.want {
			t.Errorf("%s: missing %s", tc.query, tc.want)
		}
		// Campaign deletion and change application have native MCP
		// tools. Only CLI-only actions appear among these suggestions.
		if tc.want != "" && tc.want != "p202 ltv customer erase" {
			continue
		}
		got := ""
		for _, r := range mcpCLIOnly(tree, tc.query) {
			if r.Effect == effectDestructive {
				got = r.Command
				break
			}
		}
		if got != tc.want {
			t.Errorf("%s: MCP got %q, want %q", tc.query, got, tc.want)
		}
	}
}

func TestSearchSharedLookupVerb(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for q, want := range map[string]string{
		"list campaigns then show the first campaign and the second user":     "p202 user get",
		"list users then show the first user and the second campaign":         "p202 campaign get",
		"inspect the first user and the last campaign":                        "p202 campaign get",
		"show campaign 12 and user 73":                                        "p202 user get",
		"list campaigns then show the first campaign and the second campaign": "",
	} {
		a := runSearch(tree, []string{q}, 3)
		if len(a.Steps) < 2 {
			t.Errorf("%s: no steps", q)
			continue
		}
		step := a.Steps[len(a.Steps)-1]
		if want == "" {
			if step.GoodMatch || len(step.Results) != 0 {
				t.Errorf("%s: grouped positions resolved as one", q)
			}
			continue
		}
		if !step.GoodMatch || len(step.Results) == 0 || step.Results[0].Command != want {
			t.Errorf("%s: CLI missing %s", q, want)
		}
		// Campaign get has a native tool and must not be in the CLI-only list.
		found := false
		for _, r := range mcpCLIOnly(tree, q) {
			if r.Command == "p202 campaign optimize" || r.Command == "p202 system traffic-source-owners show" {
				t.Errorf("%s: unrelated MCP command %s", q, r.Command)
			}
			if r.Command == want {
				found = true
			}
		}
		if found != (want == "p202 user get") {
			t.Errorf("%s: unexpected MCP availability for %s", q, want)
		}
	}
}

func TestSearchStagedDecisionOrder(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for _, verb := range []string{"apply", "discard"} {
		for _, subject := range []string{"changes 1 and 2", "all changes", "change 7", "staged change 5", "staged change with ID chg_0123456789abcdef01234567"} {
			task := verb + " " + subject
			valid := subject == "change 7" || strings.HasPrefix(subject, "staged change ")
			for index, q := range []string{task + " then list users", "list users then " + task} {
				a := runSearch(tree, []string{q}, 3)
				if len(a.Steps) != 2 {
					t.Errorf("%s: got %d steps", q, len(a.Steps))
					continue
				}
				step := a.Steps[index]
				if valid {
					if !step.GoodMatch || len(step.Results) == 0 || step.Results[0].Command != "p202 change "+verb {
						t.Errorf("%s: missing single change", q)
					}
					continue
				}
				if step.GoodMatch || len(step.Results) != 0 {
					t.Errorf("%s: single change recommended", q)
				}
				for _, r := range a.Results {
					if r.Effect == effectDestructive {
						t.Errorf("%s: combined %s", q, r.Command)
					}
				}
				for _, r := range mcpCLIOnly(tree, q) {
					if r.Effect == effectDestructive {
						t.Errorf("%s: MCP %s", q, r.Command)
					}
				}
			}
		}
	}
}

func TestSearchUnresolvedDeleteContinuation(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for _, q := range []string{
		"list customers then delete one and then another",
		"list customers then delete one and another",
		"list users then delete user 42 and role 5",
		"delete webhook 5 and role 6",
		"delete webhook 5 and delete role 6",
		"delete webhook 5 and all pending records",
	} {
		a := runSearch(tree, []string{q}, 5)
		if len(a.Steps) < 2 {
			t.Errorf("%s: missing steps", q)
			continue
		}
		last := a.Steps[len(a.Steps)-1]
		if last.GoodMatch || len(last.Results) != 0 {
			t.Errorf("%s: ambiguous continuation was resolved", q)
		}
		for _, r := range a.Results {
			if r.Effect == effectWrite {
				t.Errorf("%s: unrelated CLI write %s", q, r.Command)
			}
		}
		for _, r := range mcpCLIOnly(tree, q) {
			if r.Effect == effectWrite {
				t.Errorf("%s: unrelated MCP write %s", q, r.Command)
			}
		}
	}
}

func TestSearchSequentialStagedDecisions(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for _, verbs := range [][2]string{{"apply", "discard"}, {"discard", "apply"}} {
		for _, ref := range []string{"the second one", "the last", "it", "all of them"} {
			q := "list staged changes then " + verbs[0] + " the first one and " + verbs[1] + " " + ref
			a := runSearch(tree, []string{q}, 3)
			if len(a.Steps) != 3 {
				t.Errorf("%s: got %d steps", q, len(a.Steps))
				continue
			}
			for i, verb := range verbs {
				step := a.Steps[i+1]
				if i == 1 && (ref == "it" || ref == "all of them") {
					if step.GoodMatch || len(step.Results) != 0 {
						t.Errorf("%s: ambiguous change selected", q)
					}
					continue
				}
				if !step.GoodMatch || len(step.Results) == 0 || step.Results[0].Command != "p202 change "+verb {
					t.Errorf("%s: missing %s", q, verb)
				}
			}
		}
	}
}

func TestSearchListBeforeTrackerLookup(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for _, limit := range []int{1, 5} {
		url := runSearch(tree, []string{"show the tracker URL for tracker 42"}, limit)
		if len(url.Results) == 0 || url.Results[0].Command != "p202 tracker get-url" {
			t.Errorf("missing URL lookup at limit %d", limit)
		}
		for q, want := range map[string]string{
			"list trackers":      "p202 tracker list",
			"show trackers":      "p202 tracker list",
			"list landing pages": "p202 landing-page list",
			"list users":         "p202 user list",
			"list campaigns":     "p202 campaign list",
		} {
			a := runSearch(tree, []string{q}, limit)
			if !a.GoodMatch || len(a.Results) == 0 || a.Results[0].Command != want {
				t.Errorf("%s at limit %d: expected %s", q, limit, want)
			}
		}
		for q, paths := range map[string][]string{
			"list trackers then show the first one":                {"p202 tracker list", "p202 tracker get"},
			"list users and trackers":                              {"p202 user list", "p202 tracker list"},
			"list campaigns and trackers then show the second one": {"p202 campaign list", "p202 tracker list", "p202 tracker get"},
		} {
			a := runSearch(tree, []string{q}, limit)
			if len(a.Steps) != len(paths) {
				t.Errorf("%s: missing steps", q)
				continue
			}
			for i, path := range paths {
				step := a.Steps[i]
				if !step.GoodMatch || len(step.Results) == 0 || step.Results[0].Command != path {
					t.Errorf("%s at limit %d: expected %s for step %d", q, limit, path, i+1)
				}
			}
		}
	}
}

func TestSearchCheckingPageSelections(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for _, ref := range []string{"the first two", "the first 2", "the last three", "the top 5", "both", "all", "the first two of them", "the first and third", "the first two landing pages", "the first landing pages", "the first campaign"} {
		q := "list landing pages then check " + ref
		a := runSearch(tree, []string{q}, 1)
		if len(a.Steps) != 2 || a.Steps[1].GoodMatch || len(a.Steps[1].Results) != 0 {
			t.Errorf("%s: unresolved selection got a command", q)
		}
	}
	q := "check account health"
	single := runSearch(tree, []string{q}, 1)
	combined := runSearch(tree, []string{"list landing pages then " + q}, 1)
	if len(single.Results) == 0 || len(combined.Steps) != 2 || len(combined.Steps[1].Results) == 0 || combined.Steps[1].Results[0].Command != single.Results[0].Command {
		t.Error("independent account check was lost")
	}
}

func TestSearchNamedPageSelection(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for _, limit := range []int{1, 5} {
		for _, ref := range []string{"the first landing page", "the 2nd page", "the most recent landing page", "the first one"} {
			q := "list landing pages then check " + ref + " then delete it"
			a := runSearch(tree, []string{q}, limit)
			if len(a.Steps) != 3 {
				t.Errorf("%s: missing steps", q)
				continue
			}
			for i, cmd := range []string{"p202 landing-page check", "p202 landing-page delete"} {
				s := a.Steps[i+1]
				if !s.GoodMatch || len(s.Results) != 1 || s.Results[0].Command != cmd {
					t.Errorf("%s: missing %s", q, cmd)
				}
			}
		}
	}
}

func TestSearchNestedCollectionSubject(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for q, want := range map[string]string{
		"list user api keys then delete the first":     "p202 user apikey delete",
		"list user apikeys then delete the first":      "p202 user apikey delete",
		"list users then delete user api key 7":        "p202 user apikey delete",
		"list user api keys then delete them":          "",
		"list user api keys then delete it":            "",
		"list users then delete user api keys":         "",
		"list user api keys then delete the first two": "",
		"list users then delete the first":             "p202 user delete",
	} {
		for _, limit := range []int{1, 5} {
			a := runSearch(tree, []string{q}, limit)
			if len(a.Steps) != 2 {
				t.Errorf("%s: missing steps", q)
				continue
			}
			step := a.Steps[1]
			if want == "" {
				if step.GoodMatch || len(step.Results) != 0 {
					t.Errorf("%s: unexpected match %+v", q, step.Results)
				}
			} else if !step.GoodMatch || len(step.Results) != 1 || step.Results[0].Command != want {
				t.Errorf("%s: expected %s, got %+v", q, want, step.Results)
			}
		}
	}
}

func TestSearchCoordinatedSelections(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for _, q := range []string{
		"list staged changes then apply the first change and the last two",
		"list users then delete the first user and the last 2 users",
		"list customers then delete the first customer and the last two",
		"list customers then delete the first customer and the last two customers",
		"list customers then delete the first two customers and the last customer",
		"list customers then delete the first three customers please and the last customer",
		"list customers then delete the last 2 customers and the first customer",
		"list staged changes then apply the first two changes and the last change",
		"list users then delete the first two and the last user",
		"list users then delete two users and the last user",
		"list customers then delete the first twenty five customers and the last customer",
		"show campaign 42 and campaign 43 then delete it",
		"show campaign 42 and 43 then delete it",
		"show users 3 and 4 then delete them",
		"show users 3, 4 and 5 then delete it",
		"list users then show user 42 and user 43 then delete it",
		"show landing page 42 and landing page 43 then delete it",
	} {
		for _, limit := range []int{1, 5} {
			a := runSearch(tree, []string{q}, limit)
			if n := len(a.Steps); n < 2 || a.Steps[n-1].GoodMatch || len(a.Steps[n-1].Results) != 0 {
				t.Errorf("%s: unresolved selection got a command", q)
			}
			for _, r := range a.Results {
				if r.Effect == effectDestructive {
					t.Errorf("%s: suggested %s", q, r.Command)
				}
			}
		}
		for _, r := range mcpCLIOnly(tree, q) {
			if r.Effect == effectDestructive {
				t.Errorf("%s: MCP suggested %s", q, r.Command)
			}
		}
	}
}

func TestSearchCoordinatedIDs(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for prefix, want := range map[string]string{
		"show campaign 5 and 6":                    "p202 campaign get",
		"show campaign 5 and campaign 6":           "p202 campaign get",
		"show users 5 and 6":                       "p202 user get",
		"show user 5 and 6":                        "p202 user get",
		"get landing page 5, 6":                    "p202 landing-page get",
		"show change 5 and change 6":               "p202 change show",
		"show staged change 5 and staged change 6": "p202 change show",
	} {
		for _, limit := range []int{1, 5} {
			a := runSearch(tree, []string{prefix + " then list campaigns"}, limit)
			if len(a.Steps) != 3 {
				t.Errorf("%s: expected separate reads, got %d steps", prefix, len(a.Steps))
				continue
			}
			for i, command := range []string{want, want, "p202 campaign list"} {
				s := a.Steps[i]
				if !s.GoodMatch || len(s.Results) == 0 || s.Results[0].Command != command {
					t.Errorf("%s: step %d expected %s, got %+v", prefix, i, command, s.Results)
				}
			}
		}
	}
}

func TestSearchCoordinatedLookupSuffix(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for _, q := range []string{"show user 42 and 43 please", "show users 42, 43 for me", "get user 42 kindly and 43 thanks"} {
		for _, after := range []string{" then list campaigns", " then delete it"} {
			query := q + after
			a := runSearch(tree, []string{query}, 1)
			if len(a.Steps) != 3 {
				t.Errorf("%s: got %d steps", query, len(a.Steps))
				continue
			}
			for _, s := range a.Steps[:2] {
				if !s.GoodMatch || len(s.Results) == 0 || s.Results[0].Command != "p202 user get" {
					t.Errorf("%s: expected individual user reads", query)
				}
			}
			last := a.Steps[2]
			if after == " then delete it" {
				if last.GoodMatch || len(last.Results) > 0 {
					t.Errorf("%s: resolved an ambiguous deletion", query)
				}
			} else if !last.GoodMatch || len(last.Results) == 0 || last.Results[0].Command != "p202 campaign list" {
				t.Errorf("%s: lost campaign listing", query)
			}
			found := false
			for _, r := range mcpCLIOnly(tree, query) {
				if r.Command == "p202 user get" {
					found = true
				}
				if r.Effect == effectDestructive {
					t.Errorf("%s: suggested %s", query, r.Command)
				}
			}
			if !found {
				t.Errorf("%s: MCP omitted user get", query)
			}
		}
	}
	for _, extra := range []string{"43 active", "43.5", "-43", "43 more please", "43 or 44", "0"} {
		if got := expandLookupIDs([]string{"show user 42 and " + extra}); len(got) != 1 {
			t.Errorf("expanded %q as a user ID", extra)
		}
	}
}

func TestSearchPostbackURLSubject(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for _, q := range []string{"check my postback URL", "check the postback URL", "show my postback URL", "show conversion postback link", "check my conversion postback link please", "verify my postback URL", "validate the postback link"} {
		for _, limit := range []int{1, 5} {
			a := runSearch(tree, []string{q}, limit)
			if len(a.Results) == 0 || a.Results[0].Command != "p202 conversion postback-url" || a.Results[0].Effect != effectWrite {
				t.Errorf("%s: expected postback URL lookup with write effect, got %+v", q, a.Results)
			}
			if !strings.HasPrefix(q, "show") && a.GoodMatch {
				t.Errorf("%s: looking up a URL does not validate delivery", q)
			}
		}
	}
	for q, want := range map[string]string{"check campaign URLs": "p202 campaign check-urls", "check tracker links": "p202 tracker check-links"} {
		a := runSearch(tree, []string{q}, 1)
		if len(a.Results) != 1 || a.Results[0].Command != want || !a.GoodMatch {
			t.Errorf("%s: %+v", q, a.Results)
		}
	}
}

func TestSearchExplicitUpdateSubjects(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for q, want := range map[string]string{
		"list campaigns then update the first user":                   "p202 user update",
		"list users then update the first campaign":                   "p202 campaign update",
		"list users then update the first one":                        "p202 user update",
		"list campaigns then update the first one":                    "p202 campaign update",
		"list users then update the last two users":                   "",
		"list campaigns then update the first user and the last user": "",
	} {
		for _, limit := range []int{1, 5} {
			a := runSearch(tree, []string{q}, limit)
			if len(a.Steps) != 2 {
				t.Errorf("%s: %d steps", q, len(a.Steps))
				continue
			}
			s := a.Steps[1]
			if want == "" && (s.GoodMatch || len(s.Results) > 0) || want != "" && (!s.GoodMatch || len(s.Results) == 0 || s.Results[0].Command != want) {
				t.Errorf("%s: want %q, got %+v", q, want, s.Results)
			}
			for _, r := range a.Results {
				if r.Command == "p202 system traffic-source-owners split" {
					t.Errorf("%s: unexpected split", q)
				}
			}
		}
		for _, r := range mcpCLIOnly(tree, q) {
			if r.Command == "p202 system traffic-source-owners split" {
				t.Errorf("%s: MCP returned split", q)
			}
		}
	}
}

// A literal record is the same request on its own and in either order.
func TestSearchNamedRecordOrder(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for q, want := range map[string]string{
		"update user 7":         "p202 user update",
		"update campaign 7":     "p202 campaign update",
		"update landing page 7": "p202 landing-page update",
		"show user 7":           "p202 user get",
		"show campaign 7":       "p202 campaign get",
		"get landing page 7":    "p202 landing-page get",
	} {
		for _, limit := range []int{1, 5} {
			for i, query := range []string{q, q + " then list campaigns", "list campaigns then " + q} {
				a := runSearch(tree, []string{query}, limit)
				r, good := a.Results, a.GoodMatch
				if i > 0 {
					if len(a.Steps) != 2 {
						t.Errorf("%s: got %d steps", query, len(a.Steps))
						continue
					}
					r, good = a.Steps[i-1].Results, a.Steps[i-1].GoodMatch
				}
				if !good || len(r) == 0 || r[0].Command != want {
					got := ""
					if len(r) > 0 {
						got = r[0].Command
					}
					t.Errorf("%s: want %s, got %s (good %v)", query, want, got, good)
				}
				if i == 1 && strings.HasPrefix(q, "update") && (len(a.Results) == 0 || a.Results[0].Command != want) {
					t.Errorf("%s: missing leading update", query)
				}
			}
		}
	}
}

func TestSearchUpdateQuantities(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for _, subject := range []string{"two users", "both users", "2 users", "all users", "users", "user 7 and 9", "users 7 and 9", "the first two users", "three campaigns", "both landing pages", "those users", "the first and last user"} {
		request := "update " + subject
		for i, q := range []string{request, "list users and " + request, request + " then list campaigns"} {
			a := runSearch(tree, []string{q}, 5)
			if i == 0 {
				path := "p202 user update"
				switch subject {
				case "three campaigns":
					path = "p202 campaign update"
				case "both landing pages":
					path = "p202 landing-page update"
				}
				assertSelectionNeeded(t, q, a, path)
			} else if len(a.Steps) != 2 || a.Steps[2-i].GoodMatch || len(a.Steps[2-i].Results) > 0 {
				t.Errorf("%s: wanted one unresolved update", q)
			}
			for _, r := range a.Results {
				if (i != 0 && strings.HasSuffix(r.Command, " update")) || r.Command == "p202 system traffic-source-owners split" {
					t.Errorf("%s: returned %s", q, r.Command)
				}
			}
			for _, r := range mcpCLIOnly(tree, q) {
				if strings.HasSuffix(r.Command, " update") || r.Command == "p202 system traffic-source-owners split" {
					t.Errorf("%s: MCP returned %s", q, r.Command)
				}
			}
		}
	}
}

func TestSearchCoordinatedCollections(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for q, paths := range map[string][]string{
		"list campaigns and landing pages":        {"p202 campaign list", "p202 landing-page list"},
		"list users and campaigns":                {"p202 user list", "p202 campaign list"},
		"list campaigns, users and landing pages": {"p202 campaign list", "p202 user list", "p202 landing-page list"},
	} {
		a := runSearch(tree, []string{q}, 1)
		if len(a.Steps) != len(paths) {
			t.Errorf("%s: got %d steps", q, len(a.Steps))
			continue
		}
		for i, want := range paths {
			s := a.Steps[i]
			if !s.GoodMatch || len(s.Results) == 0 || s.Results[0].Command != want {
				t.Errorf("%s: missing %s", q, want)
			}
		}
	}
}

func TestSearchStagedChangeDeletion(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for q, want := range map[string]string{
		"delete staged change 42":                            "p202 change discard",
		"delete the latest staged change":                    "p202 change discard",
		"remove staged change chg_1234567890abcdef12345678":  "p202 change discard",
		"discard the latest staged change":                   "p202 change discard",
		"discard staged change chg_1234567890abcdef12345678": "p202 change discard",
		"apply staged change chg_1234567890abcdef12345678":   "p202 change apply",
		"delete staged changes":                              "",
		"delete the first two staged changes":                "",
		"discard staged changes":                             "",
		"apply both staged changes":                          "",
		"delete staged changes 7 and 8":                      "",
	} {
		for _, limit := range []int{1, 5} {
			a := runSearch(tree, []string{q}, limit)
			// Opaque change IDs can lower coverage. Keep that confidence
			// check separate from the choice of the only relevant action.
			// A position identifies the command, but a changing selection
			// is not a plain order to apply to a specific change.
			if strings.Contains(q, "latest") && (a.GoodMatch || quietRefusal(a) == "") {
				t.Errorf("%s: unconfirmed selection", q)
			}
			if want != "" && !strings.Contains(q, "chg_") && !strings.Contains(q, "latest") && !a.GoodMatch {
				t.Errorf("%s: expected a match", q)
			}
			if want == "" {
				path := "p202 change discard"
				if strings.HasPrefix(q, "apply") {
					path = "p202 change apply"
				}
				assertSelectionNeeded(t, q, a, path)
			} else if len(a.Results) != 1 || a.Results[0].Command != want {
				t.Errorf("%s: expected only %q (good=%v results=%+v)", q, want, a.GoodMatch, a.Results)
			}
			for _, r := range mcpCLIOnly(tree, q) {
				if r.Effect == effectDestructive && r.Command != want {
					t.Errorf("%s: MCP suggested %s", q, r.Command)
				}
			}
		}
	}
	for _, q := range []string{"show user 17 then delete it", "show user 17 then update it"} {
		a := runSearch(tree, []string{q}, 5)
		if len(a.Steps) != 2 || len(a.Results) != 2 || a.Results[0].Command != "p202 user get" || len(a.Steps[1].Results) == 0 || a.Results[1].Command != a.Steps[1].Results[0].Command {
			t.Errorf("%s: overall suggestions diverged from the steps", q)
		}
	}
}

func TestSearchRelatedCollections(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for q, filter := range map[string]string{
		"show campaign 42 and its users":             "",
		"show campaign 42 and its trackers":          "--aff-campaign-id 42",
		"show landing page 9 and its trackers":       "--landing-page-id 9",
		"show campaign 42 then list its trackers":    "--aff-campaign-id 42",
		"show landing page 9 then show its trackers": "--landing-page-id 9",
		"show rotator 4 then list its trackers":      "--rotator-id 4",
		"list campaigns then list their trackers":    "--aff-campaign-id",
		"list users then list their trackers":        "",
		"list campaigns then list their users":       "",
	} {
		for _, lim := range []int{1, 5} {
			a := runSearch(tree, []string{q}, lim)
			if len(a.Steps) != 2 {
				t.Errorf("%s: expected 2 steps", q)
				continue
			}
			s := a.Steps[1]
			if filter == "" {
				if s.GoodMatch || len(s.Results) > 0 {
					t.Errorf("%s: unsupported relation", q)
				}
			} else if !s.GoodMatch || len(s.Results) != 1 || s.Results[0].Command != "p202 tracker list" || !strings.Contains(s.Results[0].Try+" "+s.Results[0].Short, filter) {
				t.Errorf("%s: expected scoped tracker list", q)
			}
			for _, r := range a.Results {
				if r.Command == "p202 tracker get-url" {
					t.Errorf("%s: suggested a single URL", q)
				}
			}
		}
		for _, r := range mcpCLIOnly(tree, q) {
			if r.Command == "p202 tracker get-url" {
				t.Errorf("%s: MCP assumed a tracker ID", q)
			}
		}
	}
	for _, verb := range []string{"show", "list"} {
		q := "show campaign 42 then " + verb + " its trackers then delete the first one"
		a := runSearch(tree, []string{q}, 1)
		if len(a.Steps) != 3 || len(a.Steps[2].Results) != 1 || a.Steps[2].Results[0].Command != "p202 tracker delete" {
			t.Errorf("%s: lost tracker selection", q)
		}
	}
	a := runSearch(tree, []string{"show campaign 42 then list its trackers then delete it"}, 5)
	if len(a.Steps) != 3 || len(a.Steps[2].Results) > 0 {
		t.Error("a collection cannot supply a single record")
	}
}

func TestSearchInvalidRecordNumbers(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for _, q := range []string{
		"show campaign ID -12 then list its trackers",
		"show campaign -12 please then show its trackers",
		"show users -7 and 8 then delete the first one",
		"show users 7 and -8 then delete the first one",
		"show user -7 then update it",
		"show campaign 12.5 then list its trackers",
		"show campaign ID +12 then list its trackers",
		"show campaign ID −12 then list its trackers",
		"show campaign 0 then list its trackers",
		"update user -7", "delete user -7", "show campaign -12",
	} {
		a := runSearch(tree, []string{q}, 5)
		if a.GoodMatch || len(a.Results) != 0 {
			t.Errorf("%s: invalid record resolved", q)
		}
		for _, s := range a.Steps {
			if s.GoodMatch || len(s.Results) != 0 {
				t.Errorf("%s: resolved %s", q, s.Part)
			}
		}
		if len(mcpCLIOnly(tree, q)) != 0 {
			t.Errorf("%s: MCP returned a command", q)
		}
	}
}

func TestSearchKeepsCompoundReadOrderAtEveryLimit(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	// Campaign get can assign a public ID on first use and must retain its write label.
	for q, want := range map[string][2]commandEffect{
		sr6kReadRequest:                     {effectRead, effectRead},
		"show campaign 42 and its trackers": {effectWrite, effectRead},
	} {
		all := runSearch(tree, []string{q}, 10)
		if len(all.Steps) != 2 || len(all.Results) < 2 {
			t.Fatalf("%q: want two read steps and results", q)
		}
		for _, limit := range []int{1, 2, 3, 5, 10} {
			got := runSearch(tree, []string{q}, limit)
			if len(got.Results) != min(limit, len(all.Results)) {
				t.Fatalf("%q limit %d: %d results", q, limit, len(got.Results))
			}
			for i, r := range got.Results {
				if r.commandLine() != all.Results[i].commandLine() {
					t.Errorf("%q limit %d: got %s, want %s at %d", q, limit, r.commandLine(), all.Results[i].commandLine(), i)
				}
				if i < 2 && (len(all.Steps[i].Results) == 0 || r.Effect != want[i] || r.commandLine() != all.Steps[i].Results[0].commandLine()) {
					t.Errorf("%q limit %d: result %d (%s) does not reflect the read step", q, limit, i, r.commandLine())
				}
			}
		}
	}
}

func TestSearchKeepsQualificationsWhenSplittingSteps(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for _, q := range []string{
		"don't delete campaign 42 and campaign 43",
		"don't delete user 42 and user 43",
		"never delete user 42 then delete user 43",
		"can I delete campaign 42 and campaign 43?",
		"can I delete user 42 and user 43",
		"delete user 42, but only if inactive",
		"delete user 42, only after I approve",
		"once I approve, delete user 42",
		"delete user 42, on Monday",
		"delete user 42 on Monday",
		"stop the agent, once I confirm",
		"apply change 4 4",
		"delete campaign 42, but only if it is inactive",
		"show campaign 42. Delete it?",
		"show user 42 then delete it?",
		"list changes then discard the first if it failed",
		"show user 42 then don't delete it",
		"show user 42 then delete it unless it is active",
	} {
		a := runSearch(tree, []string{q}, 3)
		for _, step := range a.Steps {
			if step.GoodMatch && len(step.Results) > 0 && requiresExplicitOrder(step.Results[0]) {
				t.Errorf("%q: split the condition away from %s", q, step.Results[0].Command)
			}
		}
		if a.GoodMatch && len(a.Results) > 0 && requiresExplicitOrder(a.Results[0]) {
			t.Errorf("%q: confirmed %s", q, a.Results[0].Command)
		}
		for _, r := range mcpCLIOnly(tree, q) {
			if r.Effect == effectDestructive || r.Command == "p202 agent-guard kill" {
				t.Errorf("%q: MCP offered %s", q, r.Command)
			}
		}
	}
	for q, want := range map[string]string{
		"delete user 42 and user 43":  "p202 user delete",
		"show user 42 then delete it": "p202 user delete",
		"stop the agent":              "p202 agent-guard kill",
		"activate the emergency stop": "p202 agent-guard kill",
		"don't stop the agent":        "",
	} {
		found := false
		for _, r := range mcpCLIOnly(tree, q) {
			if r.Command == want {
				found = true
			} else if needsAnOrder(r.Command) || r.Effect == effectDestructive {
				t.Errorf("%q: unexpected order %s", q, r.Command)
			}
		}
		if want != "" && !found {
			t.Errorf("%q: missing %s", q, want)
		}
	}
}

func TestSearchKeepsAnOrderedRelationshipOrQuotedNameWhole(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for q, want := range map[string]string{
		"apply the pending change":                               "p202 change apply",
		"apply the geo bid change":                               "p202 destination geo-bids",
		"discard the proposed change":                            "p202 change discard",
		"remove identifier from customer 4":                      "p202 ltv customer alias remove",
		"remove 4 from click filter list 4":                      "p202 click-filter list remove",
		"remove goal 3 from campaign 5":                          "p202 goal campaign remove",
		"remove role 12 from user 3":                             "p202 user role remove",
		"delete API key 3 from user 5":                           "p202 user apikey delete",
		"delete API key 3 of user 5":                             "p202 user apikey delete",
		`delete the campaign called "Summer and delete user 42"`: "p202 campaign delete",
		`delete the campaign called "Summer, campaign 4"`:        "p202 campaign delete",
		"delete the campaign named 'Summer then delete user 42'": "p202 campaign delete",
	} {
		a := runSearch(tree, []string{q}, 3)
		if !a.GoodMatch || len(a.Results) == 0 || a.Results[0].Command != want || len(a.Steps) != 0 {
			t.Errorf("%q: want a single %s order, got %d results, good=%v, %d steps", q, want, len(a.Results), a.GoodMatch, len(a.Steps))
		}
		for _, r := range mcpCLIOnly(tree, q) {
			if r.Effect == effectDestructive && r.Command != want {
				t.Errorf("%q: MCP offered %s", q, r.Command)
			}
		}
	}
}

func TestSearchDistinguishesFetchingAndCheckingLinks(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for query, want := range map[string]string{
		"show tracking URL":              "p202 tracker get-url",
		"show all tracking URLs":         "p202 tracker bulk-urls",
		"are these tracker links broken": "p202 tracker check-links",
		"are these tracker URLs valid":   "p202 tracker check-links",
	} {
		a := runSearch(tree, []string{query}, 1)
		if len(a.Results) != 1 || a.Results[0].Command != want || a.Results[0].Effect != effectRead {
			t.Errorf("%q: want %s, got %+v", query, want, a.Results)
		}
	}
}

// "And" joins the endpoints of one report window. A following verb may
// still start a separate request with its own answer.
func TestSearchPreservesDateRangesInCompoundRequests(t *testing.T) {
	setTestHome(t, t.TempDir())
	setSearchClock(t, 2026, 12, 26)
	for _, query := range []string{
		"what did we spend between December 1 and yesterday",
		"clicks by country between December 1 and yesterday",
		"revenue between Monday and Friday",
		"total spend between 2026-12-01 and 2026-12-07",
		"ad spend between Dec 1 and Dec 7",
		"clicks between January 1, 2025 and March 31, 2025",
		`clicks for campaign named "Winter" between December 1 and yesterday`,
	} {
		a := searchJSON(t, query)
		if len(a.Steps) != 0 || a.GoodMatch || len(a.Results) == 0 || a.Results[0].Try != "" || !strings.Contains(a.Hint, "--time-from") {
			t.Errorf("%q: %d tasks, good_match %v, hint %q, results %+v", query, len(a.Steps), a.GoodMatch, a.Hint, a.Results)
		}
		if out, _, err := executeCommand("search", "--quiet", query); err == nil || out != "" {
			t.Errorf("%q: printed %q for an unresolved range", query, out)
		}
	}
	window := "what did we spend between December 1 and yesterday"
	for _, join := range []string{" and ", " then ", ", "} {
		a := searchJSON(t, window+join+"list users")
		if len(a.Steps) != 2 || a.Steps[0].Part != window || a.Steps[0].GoodMatch ||
			a.Steps[1].Part != "list users" || len(a.Steps[1].Results) == 0 || a.Steps[1].Results[0].Command != "p202 user list" {
			t.Errorf("%q: got %d tasks, expected one date range and one user list", join, len(a.Steps))
		}
	}
	named := searchJSON(t, `create a campaign named "between Monday and Friday"`)
	if strings.Contains(named.Hint, "--time-from") || len(named.Steps) != 0 {
		t.Errorf("a campaign name became a report window: %q", named.Hint)
	}
	for _, q := range []string{
		`show the review plan named "From Monday to Friday"`,
		`show the review plan called 'between Monday and Friday'`,
		`show the review plan “From Monday to Friday”`,
	} {
		plan := searchJSON(t, q)
		if len(plan.Steps) != 0 || strings.Contains(plan.Hint, "--time-from") || len(plan.Results) == 0 ||
			!strings.HasPrefix(plan.Results[0].Command, "p202 review-plan ") {
			t.Errorf("%q: expected a plan lookup, got %d steps with hint %q", q, len(plan.Steps), plan.Hint)
		}
	}
	oneDay := searchJSON(t, "clicks by country yesterday")
	if !oneDay.GoodMatch || len(oneDay.Results) == 0 || !strings.Contains(oneDay.Results[0].Try, "--period yesterday") {
		t.Error("lost the single-day report")
	}
}

func TestSearchKeepsLastWeekSeparateFromTheLastRecord(t *testing.T) {
	setTestHome(t, t.TempDir())
	for _, q := range []string{"show total revenue last week", "show clicks last month", "show total revenue last 7 days"} {
		one := searchJSON(t, q)
		both := searchJSON(t, "list campaigns then "+q)
		if len(both.Steps) != 2 || len(both.Steps[1].Results) == 0 || len(one.Results) == 0 ||
			both.Steps[1].Results[0].Command != one.Results[0].Command {
			t.Errorf("%q no longer finds the same report after a campaign list", q)
		}
	}
	last := searchJSON(t, "list campaigns then show the last one")
	if len(last.Steps) != 2 || len(last.Steps[1].Results) == 0 || last.Steps[1].Results[0].Command != "p202 campaign get" {
		t.Error("lost the last campaign selection")
	}
}
