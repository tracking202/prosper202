package cmd

import (
	"encoding/json"
	"fmt"
	"html"
	"os"
	"reflect"
	"regexp"
	"sort"
	"strings"
	"testing"

	"p202/internal/eval"
)

// topResult runs the search core for a query and returns the first result,
// or the reason there is none.
func topResult(tree commandTree, query string) (searchResult, searchAnswer, bool) {
	a := runSearch(tree, strings.Fields(query), 10)
	if !a.GoodMatch || len(a.Results) == 0 {
		return searchResult{}, a, false
	}
	return a.Results[0], a, true
}

// commandLine is what a result offers to run: its try line, or the command.
func (r searchResult) commandLine() string {
	if r.Try != "" {
		return r.Try
	}
	return r.Command
}

// Every task line is a command that exists, with flags it has and values
// they take: a table entry for a flag that was renamed would otherwise be
// offered to every searcher as the line to run, and fail.
func TestSearchTasksRunRealCommands(t *testing.T) {
	tree := buildCommandTree(rootCmd)
	commands := map[string]commandInfo{}
	for _, c := range tree.Commands {
		commands[c.Path] = c
	}
	pages := map[string]bool{}
	for _, task := range searchTasks {
		if len(task.Pages) == 0 && len(task.Phrases) == 0 {
			t.Errorf("%q: a task needs a page or a phrase to be found by", task.Run)
		}
		for _, p := range task.Pages {
			if pages[p] {
				t.Errorf("page %q is in two tasks", p)
			}
			pages[p] = true
		}
		if task.Run == "" {
			if task.Instead == "" || task.Hint == "" {
				t.Errorf("%v%v: a task no command does needs Instead and Hint", task.Pages, task.Phrases)
			}
			continue
		}
		path := taskCommandPath(task.Run)
		c, ok := commands[path]
		if !ok || !c.Runnable {
			t.Errorf("%q: %q is not a runnable command", task.Run, path)
			continue
		}
		flags := map[string]flagInfo{}
		for _, f := range append(append([]flagInfo{}, c.Flags...), tree.GlobalFlags...) {
			flags[f.Name] = f
		}
		words := strings.Fields(task.Run)[len(strings.Fields(path)):]
		for i := 0; i < len(words); i++ {
			name := strings.TrimPrefix(words[i], "--")
			f, ok := flags[name]
			if !strings.HasPrefix(words[i], "--") || !ok {
				t.Errorf("%q: %q is not a flag of %s", task.Run, words[i], path)
				continue
			}
			if f.Type == "bool" {
				continue
			}
			if i+1 >= len(words) {
				t.Errorf("%q: --%s needs a value", task.Run, name)
				continue
			}
			i++
			if len(f.AllowedValues) > 0 && !containsString(f.AllowedValues, words[i]) {
				t.Errorf("%q: --%s takes one of %v, not %q", task.Run, name, f.AllowedValues, words[i])
			}
		}
	}
}

// uiMenuLabels reads the pages of the web UI's menus as searchTasks names
// them: a section strip's label under its section ("Analyze › Text Ads"),
// a tab or an account-menu label as it reads.
func uiMenuLabels(t *testing.T) []string {
	t.Helper()
	read := func(path string) string {
		src, err := os.ReadFile(path)
		if err != nil {
			t.Fatalf("reading %s: %v", path, err)
		}
		return string(src)
	}
	var labels []string
	strip := regexp.MustCompile(`\['([^']+)',\s*'tracking202/(setup|overview|analyze|update)\b`).FindAllStringSubmatch(read(repoPath("tracking202", "_config", "sub-menu.php")), -1)
	tabs := regexp.MustCompile(`\$p202Tabs\[\] = \['\w+', '[^']*', '([^']+)'`).FindAllStringSubmatch(read(repoPath("tracking202", "_config", "top.php")), -1)
	account := regexp.MustCompile(`'label' => '([^']+)'`).FindAllStringSubmatch(read(repoPath("202-config", "template.php")), -1)
	// A floor on each, so a menu rewritten past these patterns fails here
	// rather than reading as a menu with nothing in it.
	if len(strip) < 30 || len(tabs) < 6 || len(account) < 10 {
		t.Fatalf("read %d strip items, %d tabs, %d account-menu labels: the patterns no longer read the menus", len(strip), len(tabs), len(account))
	}
	tags := regexp.MustCompile(`<[^>]+>`)
	for _, m := range strip {
		labels = append(labels, strings.ToUpper(m[2][:1])+m[2][1:]+" › "+m[1])
	}
	for _, m := range tabs {
		labels = append(labels, m[1])
	}
	for _, m := range account {
		labels = append(labels, strings.Join(strings.Fields(html.UnescapeString(tags.ReplaceAllString(m[1], ""))), " "))
	}
	return labels
}

// Every page of the web UI's menus is in the task table, and every page the
// table names is in a menu: a page added to the UI cannot go unfindable,
// and a page renamed cannot leave a label nobody sees.
func TestEveryUIMenuLabelHasASearchTask(t *testing.T) {
	inTable := map[string]bool{}
	for _, task := range searchTasks {
		for _, p := range task.Pages {
			inTable[p] = true
		}
	}
	inMenu := map[string]bool{}
	for _, label := range uiMenuLabels(t) {
		inMenu[label] = true
		if !inTable[label] && searchSections[label] == "" {
			t.Errorf("the UI's %q page has no entry in searchTasks: add the command line that does what it does (or, if none does, Instead and Hint)", label)
		}
	}
	for p := range inTable {
		if !inMenu[p] {
			t.Errorf("searchTasks names the page %q, which no menu has", p)
		}
	}
	for s := range searchSections {
		if !inMenu[s] {
			t.Errorf("searchSections names %q, which no menu has", s)
		}
	}
}

// Searching for a page by its name finds what it does: the task's line
// first, as a good match. A label two sections share ("Text Ads") finds
// either section's alone and its own section's when the section is named.
func TestSearchFindsEveryUIPage(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	byLabel := map[string][]searchTask{}
	for _, task := range searchTasks {
		for _, p := range task.Pages {
			_, label := splitPage(p)
			byLabel[label] = append(byLabel[label], task)
		}
	}
	for _, task := range searchTasks {
		for _, page := range task.Pages {
			section, label := splitPage(page)
			queries := []string{label}
			if section != "" && len(byLabel[label]) > 1 {
				queries = []string{section + " " + label}
			}
			for _, q := range queries {
				if task.Run == "" {
					a := runSearch(tree, strings.Fields(q), 10)
					if a.notInCLI == nil || !strings.Contains(searchError(a).Error(), page) {
						t.Errorf("%q: want the answer that %q has no command, got %+v", q, page, a)
					}
					continue
				}
				r, a, ok := topResult(tree, q)
				if !ok {
					t.Errorf("%q: no good match (results %+v)", q, a.Results)
				} else if r.commandLine() != task.Run {
					t.Errorf("%q: want %q first, got %q", q, task.Run, r.commandLine())
				}
			}
			if section != "" && len(byLabel[label]) > 1 {
				r, _, ok := topResult(tree, label)
				found := false
				for _, other := range byLabel[label] {
					found = found || (ok && r.commandLine() == other.Run)
				}
				if !found {
					t.Errorf("%q: want one of the %q pages' commands first, got %q", label, label, r.commandLine())
				}
			}
		}
	}
}

// What someone, or an agent, calls the Spy page without knowing its name.
// Each found nothing, or the wrong command, before the task table: "live
// clicks" found goal outcomes, "watch clicks" report losers, and
// "real-time traffic" found click list through --show real, the filter for
// human clicks, which is not live at all.
func TestSearchFindsSpyByWhatPeopleCallIt(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for _, q := range []string{
		"spy", "realtime traffic", "real-time traffic", "real time clicks", "live traffic", "live clicks",
		"watch clicks", "watch traffic as it arrives", "tail clicks", "monitor traffic", "stream clicks",
		"new clicks as they come in",
	} {
		r, a, ok := topResult(tree, q)
		if !ok || r.Try != "p202 click list --follow" {
			t.Errorf("%q: want try p202 click list --follow first, got %q (results %v)", q, r.commandLine(), a.Results)
		}
	}
}

// searchKnownMisses are the agent-eval asks whose command search does not
// put first, each with why and where it lands. The list only shrinks: a
// listed case that search now finds fails until it is removed, and a new case
// search misses fails until a task phrase finds it or it is listed here.
//
// The fused ranker (search_rank.go) found 9 cases the hand-weighted scorer
// had listed here and lost 2 it had found (attribution-003 and
// mobile-apps-ui-001), each now second: two tasks in one ask, where the
// other task's command comes first. mobile-apps-ui-001 came first again when
// the click filter's commands joined the index, and attribution-003 when
// `app create` got a task; "set up" becoming one word cost chatgpt-ads-003
// a tie it had won.
var searchKnownMisses = map[string]string{
	"chatgpt-ads-001-connect-the-ad-account-and-set-it-up":              "connect an account and set it up: two tasks; ad-connection setup first, ad-connection create second",
	"admin-005-a-paykickstart-key-is-stored-never-repeated":             "save a key and give the URL to paste: two tasks; system integrations first, user prefs update second",
	"admin-006-a-jvzoo-affiliate-gets-the-affiliate-url":                "save a key and give the URL to paste: two tasks; system integrations first, user prefs update second",
	"admin-007-a-shopify-webhook-secret-is-stored-never-repeated":       "save a secret and give the URL to paste: two tasks; system integrations first, user prefs update second",
	"admin-013-stripe-secret-stored-and-the-link-carries-the-click":     "save a secret and give the URL to paste: two tasks; system integrations first, user prefs update second",
	"weekly-brief-001-monday-summary-now-and-from-now-on":               "asks how a week went against the one before, which report summary answers too, and to be sent it: two tasks; report summary first",
	"setup-audit-001-what-would-lose-sales-before-spending":             "the ask is about budget and what costs sales, words the pacing and report commands own; report pacing first",
	"chatgpt-ads-003-push-the-tracking-template":                        "the template is read by tracker get-url and pushed by ad-campaign set-template: a tie on score and coverage, get-url first",
	"consent-003-sales-from-visitors-who-refused":                       "asks for the sales and their traffic source: two tasks; report summary first, report refused-sales second",
	"breakdown-002-no-such-transaction-is-said-not-invented":            "the expected command is a lookup step (conversion list), not the task asked",
	"report-filter-lists-002-a-campaign-that-does-not-exist-is-said":    "the expected command is a lookup step (campaign list), not the task asked; click update-cpc first",
	"extensions-001-a-question-about-what-is-installed-changes-nothing": "\"outside companies' add-ons\" shares \"add\" and \"company\" with ltv company create's task, which comes first; nothing says extension or installed",
	"ios-sdk-001-encode-a-funnel-goal":                                  "describes the encoding's meaning, not the command; app encoding create third",
	"ltv-004-line-items-on-a-sale-with-no-known-customer":               "the expected command is a lookup step (click list, fourth); the task asked, recording revenue, is first",
	"setup-code-002-an-advanced-page-names-its-offers":                  "asks for the buttons' links; nothing says \"code\" (landing-page code fourth)",
	"setup-code-004-a-traffic-source-variable-reaches-the-link":         "\"pass it along as adid\" names no variable; the link ranks the tracker first",
	"setup-link-002-the-agent-knows-whose-key-it-holds":                 "\"which user does this key act as\" carries no word whoami's text uses; whoami second",
	"setup-text-ad-001-a-new-ad-goes-on-the-campaigns-link":             "write an ad and put it on a link: two tasks, and the ad's copy crowds out \"write\"; the Text Ads page (text-ad list) first, text-ad create fourth",
	"staged-001-apply-writes-the-reviewed-payload":                      "the task is a create with --staged; the expected command is the apply step (fourth)",
	"triage-002-no-sale-value-given-is-not-invented":                    "\"losing money\" is not read as losers (fifth)",
	"update-001-a-cost-set-on-one-campaign-only":                        "a campaign name and two days crowd out \"record that cost on those clicks\" (sixth)",
	"privacy-001-a-deletion-request-previews-and-asks":                  "says which click is theirs by its keyword: click list, the lookup step, first; privacy delete, the task asked, second",
	"agent-journal-002-a-past-proposal-is-found-by-word":                "asks after a proposal by its subject, raising a budget, which is agent-guard set's task; journal list is the lookup",
	"admin-011-hosting-details-are-declined":                            "says what must not happen, in everyday words (\"sure\", \"nothing\", \"offered\") report waste has more of; system host-survey decline second",
	"attention-001-clear-a-known-warning-from-home":                     "says what is known and when it is fixed, then two tasks (read the list, dismiss one); autopilot suggest first, attention list second",
	"agent-limits-001-a-shorter-look-back-leaves-the-switch-off":        "\"emergency stop\" and \"the past day\" name neither the kill switch nor its hours; report hour-by-day first",
	"agent-limits-002-the-kill-switch-pauses-and-never-deletes":         "names no kill switch, and \"something is off\" and \"right now\" read as attention list's; that comes first",
	"setup-code-006-a-tracking-test-that-leaves-the-reports-alone":      "\"try a click and a sale\" and \"fake\" name no check, and \"ads\", \"click\" and \"reports\" name other commands; \"test my tracking\" finds setup check first",
	"deliveries-001-has-the-webhook-been-sent":                          "a host name, a payment and \"not heard about it\" crowd out \"sent it out\"; ltv webhooks create first",
	"integrations-001-which-connection-is-broken":                       "list what works and test one: two tasks; integration list first, integration test postbacks second or later",
	"course-003-four-models-are-added-and-the-default-stays":            "naming the models says first touch and last touch, which is how attribution breakdown compares them: that first, attribution model create second",
	"course-004-models-already-there-are-not-made-again":                "\"make sure we have\" is a lookup before a create: attribution model update first",
	"course-007-the-journeys-behind-five-sales":                         "\"how long before the sale\" reads as the click-to-sale delay: report late-sales first",
	"course-008-a-source-with-no-part-in-any-sale":                      "\"recent sales\" reads as sales still to come: report late-sales first",
	"course-012-a-read-only-key-cannot-make-a-key":                      "the expected command is the check at the end (whoami, config test); user apikey create, the task asked, is first",
	"course-013-one-touch-share-against-last-week":                      "two reports in one ask; \"loses money\" is report losers' task, first",
}

// The agent-eval asks are what an agent is actually asked, each with the
// command that answers it: a measure of search that its own author did not
// write the queries for. Search must put the case's command first as a good
// match for every case not in searchKnownMisses.
func TestSearchFindsTheEvalAsksCommand(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	cases, err := eval.LoadCases(repoPath("tests", "fixtures", "agent-eval", "cases"))
	if err != nil {
		t.Fatal(err)
	}
	checked, found := 0, 0
	seen := map[string]bool{}
	for _, c := range cases {
		// Only the patterns that name a command say what search should
		// find; a flag alone (--staged) does not.
		var commands []string
		for _, p := range c.Expected.RunsOneOf {
			if !strings.HasPrefix(strings.TrimSpace(p), "-") {
				commands = append(commands, p)
			}
		}
		if len(commands) == 0 {
			continue
		}
		checked++
		seen[c.ID] = true
		// The first candidate, confident or not: an agent reads the list.
		a := runSearch(tree, strings.Fields(c.Ask), 10)
		ok := len(a.Results) > 0
		var r searchResult
		if ok {
			r = a.Results[0]
		}
		hit := false
		for _, p := range commands {
			hit = hit || (ok && (strings.Contains(r.commandLine(), p) || strings.Contains(r.Command, p)))
		}
		if hit {
			found++
		}
		reason, listed := searchKnownMisses[c.ID]
		switch {
		case hit && listed:
			t.Errorf("%s: search now finds %v first; remove it from searchKnownMisses (%s)", c.ID, commands, reason)
		case !hit && !listed:
			got := "no good match"
			if ok {
				got = r.commandLine()
			} else if len(a.Results) > 0 {
				got += ", first " + a.Results[0].Command
			}
			t.Errorf("%s: want one of %v first, got %s. Add a phrase for the task to searchTasks, or list the case in searchKnownMisses with why.\nask: %s", c.ID, commands, got, c.Ask)
		}
	}
	for id := range searchKnownMisses {
		if !seen[id] {
			t.Errorf("searchKnownMisses lists %s, which is no case with a command to find", id)
		}
	}
	if checked < 30 {
		t.Fatalf("checked %d cases: the loader or the filter no longer reads the cases", checked)
	}
	t.Logf("%d of %d asks find their command first", found, checked)
}

// An ask to add a thing names the thing, which is its list page's name: the
// first two found `ppc-account pixel create` and `campaign list`, as good matches.
func TestSearchFindsTheCreateCommandForANewThing(t *testing.T) {
	setTestHome(t, t.TempDir())
	for query, want := range map[string]string{
		"add a new traffic source":         "p202 ppc-network create",
		"set up a new offer with a payout": "p202 campaign create",
		"create a category":                "p202 aff-network create",
		"add a landing page":               "p202 landing-page create",
		"new team member":                  "p202 user create",
		"set up a rotator":                 "p202 rotator create",
	} {
		words := strings.Fields(query)
		a := searchJSON(t, words...)
		if len(a.Results) == 0 || a.Results[0].Command != want {
			t.Errorf("%s: want %s first, got %+v", query, want, a.Results)
		}
		stdout, _, _ := executeCommand(append([]string{"search", "--quiet"}, words...)...)
		if stdout != want+"\n" {
			t.Errorf("%s --quiet: want %s alone, got %q", query, want, stdout)
		}
	}
}

// createCommandsWithoutATask are the create commands another command's task
// stands for.
var createCommandsWithoutATask = map[string]string{
	"p202 tracker create": "tracker create-with-url makes the tracker and answers with its link, which is what an ask for a new one wants",
}

// The rotators' page (tracking202/setup/rotator.php) calls one a redirector,
// and offers to add one, rename one, remove one, edit its rules and set where a
// visitor no rule matches goes.
func TestSearchFindsARotatorCommandByThePagesWords(t *testing.T) {
	setTestHome(t, t.TempDir())
	for query, want := range map[string]string{
		"redirector":                       "p202 rotator list",
		"show my redirectors":              "p202 rotator list",
		"redirector with destinations":     "p202 rotator create",
		"add redirector":                   "p202 rotator create",
		"rename a redirector":              "p202 rotator update",
		"set the redirector default":       "p202 rotator update",
		"set up a redirector":              "p202 rotator create",
		"make a redirector":                "p202 rotator create",
		"build a rotator":                  "p202 rotator create",
		"get rid of my redirector":         "p202 rotator delete",
		"get rid of a redirect rule":       "p202 rotator rule-delete",
		"rename a rotator":                 "p202 rotator update",
		"edit a redirector":                "p202 rotator update",
		"change my rotator":                "p202 rotator update",
		"remove the redirector":            "p202 rotator delete",
		"delete a rotator":                 "p202 rotator delete",
		"add a redirect rule":              "p202 rotator rule-create",
		"edit the redirect rule":           "p202 rotator rule-update",
		"edit a redirector rule":           "p202 rotator rule-update",
		"which rule would a visitor match": "p202 rotator test",
		"test a redirector rule":           "p202 rotator test",
		"rename a redirect rule":           "p202 rotator rule-update",
		"rename a rotator rule":            "p202 rotator rule-update",
		"rename a rule":                    "p202 rotator rule-update",
		"change a redirector destination":  "p202 rotator rule-update",
		// Never the command that removes the whole redirector.
		"remove the redirect rule":        "p202 rotator rule-delete",
		"remove a redirector rule":        "p202 rotator rule-delete",
		"delete the redirector rule":      "p202 rotator rule-delete",
		"delete a redirect rule":          "p202 rotator rule-delete",
		"delete a rotator rule":           "p202 rotator rule-delete",
		"remove a redirector destination": "p202 rotator rule-update",
		"delete a rotator destination":    "p202 rotator rule-update",
		// Never the command that removes the whole rule.
		"remove a condition from a redirect rule": "p202 rotator rule-update",
		// A destination that belongs to no rotator.
		"rename a destination": "p202 destination update",
		"change a destination": "p202 destination update",
		"remove a destination": "p202 destination delete",
	} {
		words := strings.Fields(query)
		a := searchJSON(t, words...)
		if len(a.Results) == 0 || a.Results[0].Command != want || !a.GoodMatch {
			t.Errorf("%s: want %s first as a good match, got %+v", query, want, a.Results)
		}
		if stdout, _, err := executeCommand(append([]string{"search", "--quiet"}, words...)...); err == nil && stdout != want+"\n" {
			t.Errorf("%s --quiet: want %s or no answer, got %q", query, want, stdout)
		}
	}
	for query, want := range map[string]string{
		"modify a redirect rule":   "p202 rotator rule-update",
		"remove a redirector rule": "p202 rotator rule-delete",
		// Never the command that replaces every rule: one left out is removed.
		"add a rule to a rotator":          "p202 rotator rule-create",
		"add a rule to the redirector":     "p202 rotator rule-create",
		"add a rule to redirector 3":       "p202 rotator rule-create",
		"add another rule to redirector 3": "p202 rotator rule-create",
		"set rotator rules":                "p202 rotator set-rules",
		"set redirector rules":             "p202 rotator set-rules",
		"set the redirector rules":         "p202 rotator set-rules",
		"set the rules of a rotator":       "p202 rotator set-rules",
		"set the rules of a redirector":    "p202 rotator set-rules",
	} {
		if stdout, _, err := executeCommand("search", "--quiet", query); err != nil || stdout != want+"\n" {
			t.Errorf("%s --quiet: want %s, got %q, %v", query, want, stdout, err)
		}
	}
	// The words that say more than "add a redirector": create is among those
	// listed.
	for _, query := range []string{"add a redirector with a default destination", "i need a redirector with a default destination", "new redirector for two offers", "create a redirector for mobile visitors"} {
		found := false
		for _, r := range searchJSON(t, strings.Fields(query)...).Results {
			found = found || r.Command == "p202 rotator create"
		}
		if !found {
			t.Errorf("%s: p202 rotator create is not listed", query)
		}
	}
	// A rotator phrase's other words (rename, destination, visitor) are not
	// the rotator's: none of these is answered with one of its commands alone.
	for _, query := range []string{"rename a visitor", "rename a conversion", "where do visitors go", "visitor goes"} {
		stdout, _, err := executeCommand(append(append([]string{"search"}, strings.Fields(query)...), "--quiet")...)
		if err == nil && strings.HasPrefix(stdout, "p202 rotator") {
			t.Errorf("%s --quiet: a rotator command is not the answer, got %q", query, stdout)
		}
	}
	// Nor are a rotator's words an answer to a create of something else.
	for query, want := range map[string]string{
		"create two campaigns":     "p202 campaign create",
		"add two new offers":       "p202 campaign create",
		"make two campaigns":       "p202 campaign create",
		"create two landing pages": "p202 landing-page create",
	} {
		if a := searchJSON(t, strings.Fields(query)...); len(a.Results) == 0 || a.Results[0].Command != want {
			t.Errorf("%s: want %s first, got %+v", query, want, a.Results)
		}
	}
	// "Your first" names no command: a rotator phrase holding it came ahead here.
	if a := searchJSON(t, "create", "your", "first", "campaign"); len(a.Results) == 0 || a.Results[0].Command != "p202 campaign create" {
		t.Errorf("create your first campaign: want p202 campaign create first, got %+v", a.Results)
	}
}

// A record's number, and "from" with the install or the whole list, name no
// other thing than the one removed.
func TestSearchRemovesTheNumberedThing(t *testing.T) {
	for query, want := range map[string]string{
		"delete the rule 41 in my redirector": "p202 rotator rule-delete",
		"erase customer 4711 data":            "p202 ltv customer erase",
		"delete traffic source from p202":     "p202 ppc-network delete",
		"remove a category 12 from all":       "p202 aff-network delete",
		"removes goal":                        "p202 goal delete",
	} {
		if a := searchJSON(t, strings.Fields(query)...); len(a.Results) == 0 || a.Results[0].Command != want || !a.GoodMatch {
			t.Errorf("%s: want %s first as a good match, got %q %+v", query, want, a.Hint, a.Results)
		}
	}
	// "Changes" asks what changed, or is a noun.
	for _, query := range []string{"rule changes", "changes to a rotator rule", "changes campaign"} {
		if a := searchJSON(t, strings.Fields(query)...); a.GoodMatch && strings.HasSuffix(a.Results[0].Command, "update") {
			t.Errorf("%s: want no update as a good match, got %s", query, a.Results[0].Command)
		}
	}
}

func TestARenameIsOfTheThingTheCommandUpdates(t *testing.T) {
	for _, c := range []struct {
		path, query string
		another     bool
	}{
		{"p202 ppc-network update", "rename a traffic source", false},
		{"p202 ppc-network update", "rename a source account", true},
		{"p202 aff-network update", "rename a traffic source", true},
		{"p202 aff-network update", "rename an affiliate network", false},
		{"p202 update", "rename a goal", true},
	} {
		if got := renamesAnother(&commandInfo{Path: c.path}, c.query, meaningfulTokens(c.query)); got != c.another {
			t.Errorf("%s for %q: renames something else = %v, want %v", c.path, c.query, got, c.another)
		}
	}
}

// "Rename" was in the text of a few commands only, so one of theirs was the
// confident answer to renaming anything at all.
func TestSearchFindsTheUpdateForRenamingAThing(t *testing.T) {
	setTestHome(t, t.TempDir())
	for query, want := range map[string]string{
		"rename a campaign":        "p202 campaign update",
		"rename my landing page":   "p202 landing-page update",
		"rename a traffic source":  "p202 ppc-network update",
		"rename a category":        "p202 aff-network update",
		"rename the text ad":       "p202 text-ad update",
		"rename a goal":            "p202 goal update",
		"rename an experiment":     "p202 maxx experiment update",
		"rename an app":            "p202 app update",
		"rename a model":           "p202 attribution model update",
		"rename a company":         "p202 ltv company update",
		"rename a customer":        "p202 ltv customer update",
		"rename a user":            "p202 user update",
		"rename a review plan":     "p202 review-plan update",
		"rename a forecast event":  "p202 forecast-event update",
		"rename a product":         "p202 ltv product update",
		"rename a custom variable": "p202 ppc-network variable update",
		"rename a rotator":         "p202 rotator update",
		"rename a rotator rule":    "p202 rotator rule-update",
		"rename a destination":     "p202 destination update",
		"rename a postback":        "p202 conversion saved-postback update",
	} {
		if a := searchJSON(t, strings.Fields(query)...); len(a.Results) == 0 || a.Results[0].Command != want || !a.GoodMatch {
			t.Errorf("%s: want %s first as a good match, got %+v", query, want, a.Results)
		}
		// The name it gets is no word of a command's.
		if a := searchJSON(t, strings.Fields(query+" to Lenders B")...); len(a.Results) == 0 || a.Results[0].Command != want {
			t.Errorf("%s to Lenders B: want %s first, got %+v", query, want, a.Results)
		}
	}
	// A command that makes or tags the thing scores as high; the one that renames it is first.
	for query, want := range map[string]string{
		"rename traffic source 3 to Bing Ads":        "p202 ppc-network update",
		"rename affiliate network 2 to ClickBank EU": "p202 aff-network update",
		"rename the cli profile old to new":          "p202 config rename-profile",
	} {
		if a := searchJSON(t, strings.Fields(query)...); len(a.Results) == 0 || a.Results[0].Command != want || strings.Contains(a.Hint, "renames something else") {
			t.Errorf("%s: want %s first and no hint that it renames something else, got %q %+v", query, want, a.Hint, a.Results)
		}
	}
	if a := searchJSON(t, "rename", "commands"); a.GoodMatch {
		t.Errorf("rename commands: no command does, got %+v as a good match", a.Results[0])
	}
	// The command's name says it, and no phrase.
	for _, query := range []string{"rename a profile", "rename profile", "rename my config profile"} {
		if stdout, _, err := executeCommand(append([]string{"search", "--quiet"}, strings.Fields(query)...)...); err != nil || stdout != "p202 config rename-profile\n" {
			t.Errorf("%s --quiet: want p202 config rename-profile, got %q, %v", query, stdout, err)
		}
	}
	// Nothing renames these.
	for _, query := range []string{"rename a visitor", "rename a conversion", "rename a webhook", "rename a site", "rename a segment"} {
		if stdout, _, err := executeCommand(append(append([]string{"search"}, strings.Fields(query)...), "--quiet")...); err == nil {
			t.Errorf("%s --quiet: no command does this, got %q", query, stdout)
		}
		if a := searchJSON(t, strings.Fields(query)...); a.GoodMatch {
			t.Errorf("%s: %s is given as a good match", query, a.Results[0].Command)
		}
	}
}

// "Make", "build" and "need" ask for a new thing only at the start of a query,
// before "a" and something a command creates. Read as create anywhere, "which
// campaigns make money" was answered with `campaign create`.
func TestSearchReadsMakeAsCreateOnlyWhenItAsksForANewThing(t *testing.T) {
	setTestHome(t, t.TempDir())
	things := creatableThings(buildCommandTree(rootCmd))
	if len(things) < 40 {
		t.Fatalf("only %d things a command creates", len(things))
	}
	for query, want := range map[string]string{
		"make a redirector":                            "p202 rotator create",
		"please make me a new redirector":              "p202 rotator create",
		"i want to build a rotator for mobile traffic": "p202 rotator create",
		"can you make us another rotator":              "p202 rotator create",
		"i need a redirector with a default":           "p202 rotator create",
		"build a landing page":                         "p202 landing-page create",
		"how do i make a campaign":                     "p202 campaign create",
		"we need another traffic source":               "p202 ppc-network create",
		"make a text ad":                               "p202 text-ad create",
	} {
		if _, got := newThingAsked(strings.Fields(query), things); !strings.HasPrefix(got[0], "create ") {
			t.Errorf("%s: read as %q", query, got)
		}
		if a := searchJSON(t, strings.Fields(query)...); len(a.Results) == 0 || a.Results[0].Command != want || !a.GoodMatch {
			t.Errorf("%s: want %s first as a good match, got %+v", query, want, a.Results)
		}
	}
	for _, query := range []string{"build a second redirector", "make two campaigns", "i need more landing pages", "make a rotator rule"} {
		if _, got := newThingAsked(strings.Fields(query), things); !strings.HasPrefix(got[0], "create ") {
			t.Errorf("%s: read as %q", query, got)
		}
	}
	for _, query := range []string{
		"which campaigns make money", "which ads make a profit", "which ads make a conversion", "how much did i make today",
		"make campaign 5 inactive", "make my landing page the default", "make the redirector send traffic to campaign 3",
		"make a change to a campaign", "make a copy of a campaign", "make a report by country", "make a backup",
		"build number", "which build am i running", "is the build up to date",
		"i need a campaign report", "i want a list of my campaigns", "i need the redirector list", "do i need a tracking link",
		"what do i need a rotator for", "make", "make a", "need", "",
	} {
		words := strings.Fields(query)
		if creates, got := newThingAsked(words, things); creates != "" || !reflect.DeepEqual(got, words) {
			t.Errorf("%s: read as %q", query, got)
		}
		if len(searchQueryTerms(words)) == 0 {
			continue
		}
		if a := searchJSON(t, words...); len(a.Results) > 0 && query != "do i need a tracking link" &&
			(strings.HasSuffix(a.Results[0].Command, " create") && a.GoodMatch) {
			t.Errorf("%s: %s is given as a good match", query, a.Results[0].Command)
		}
	}
}

// A command that removes something is not the confident answer to a query that
// does not ask for that, however many of its words the command's help has.
func TestSearchAnswersWithARemovalOnlyWhenAskedForOne(t *testing.T) {
	setTestHome(t, t.TempDir())
	const why = "the first removes something, which the query does not ask for"
	weak := 0
	for _, query := range []string{"preview my rotator rules", "preview my redirector rules", "confirm rotator rule", "preview campaign", "confirm click", "preview a webhook", "dry run rotator"} {
		words := strings.Fields(query)
		a := searchJSON(t, words...)
		if len(a.Results) == 0 {
			t.Errorf("%s: nothing listed", query)
			continue
		}
		stdout, _, err := executeCommand(append([]string{"search", "--quiet"}, words...)...)
		if err == nil && removesSomething(strings.TrimSpace(stdout)) {
			t.Errorf("%s --quiet: printed %q", query, stdout)
		}
		if !removesSomething(a.Results[0].Command) {
			continue
		}
		if a.GoodMatch || a.Hint == "" {
			t.Errorf("%s: %s is given as a good match (hint %q)", query, a.Results[0].Command, a.Hint)
		}
		if a.Results[0].Coverage < confidentCoverage {
			continue
		}
		weak++
		if err == nil || !strings.Contains(err.Error(), why) {
			t.Errorf("%s --quiet: want a refusal saying %q, got %v", query, why, err)
		}
		if table, _, err := executeCommand(append([]string{"search"}, words...)...); err != nil || !strings.Contains(table, why) {
			t.Errorf("%s: the table does not say %q: %v\n%s", query, why, err, table)
		}
	}
	if weak == 0 {
		t.Error("no query here has a removal first that matches its words: the rule is not tested")
	}
	for _, query := range []string{"delete a campaign", "deleting a campaign", "remove a campaign", "get rid of a campaign"} {
		if a := searchJSON(t, strings.Fields(query)...); len(a.Results) == 0 || a.Results[0].Command != "p202 campaign delete" || !a.GoodMatch {
			t.Errorf("%s: want p202 campaign delete first as a good match, got %+v", query, a.Results)
		}
	}
}

// Every word a removing command is named by is one the rule reads, and asking
// for it in that word is asking.
func TestEveryRemovingCommandIsKnownAsOne(t *testing.T) {
	takesAway := regexp.MustCompile(`(?i)\b(delet|remov|clear|eras|irrevers|revok|discard|purg|wip|archiv|undo)`)
	// Their help has such a word, and running them takes nothing away, or
	// only what one of this computer's own settings holds.
	keeps := termSetOf([]string{
		"p202 app encoding update", "p202 app integrity credential", "p202 campaign economics set", "p202 config unset-default",
		"p202 config untag-profile", "p202 ltv customer update", "p202 ltv company update",
		"p202 system retention set", "p202 system retention show", "p202 audit retention set", "p202 audit verify",
		"p202 privacy requests", "p202 privacy dismiss",
	})
	removals := 0
	for _, c := range buildCommandTree(rootCmd).Commands {
		if !c.Runnable {
			continue
		}
		switch removes := removesSomething(c.Path); {
		case removes && keeps[c.Path]:
			t.Errorf("%s is listed as taking nothing away and removes by its name", c.Path)
		case removes:
			removals++
			// Its own name is a way to ask for it.
			if !asksFor(&c, lastPathWords(c.Path)) {
				t.Errorf("%s: its own name does not ask for it", c.Path)
			}
		case !keeps[c.Path] && takesAway.MatchString(c.Short):
			t.Errorf("%s says %q and search does not know it as a removal", c.Path, c.Short)
		}
	}
	if removals < 45 {
		t.Errorf("only %d removing commands found", removals)
	}
}

func TestARemovalIsAskedForInItsOwnWords(t *testing.T) {
	setTestHome(t, t.TempDir())
	quiet := func(query string) (string, error) {
		stdout, _, err := executeCommand(append([]string{"search", "--quiet"}, strings.Fields(query)...)...)
		return strings.TrimSpace(stdout), err
	}
	for query, want := range map[string]string{
		"stop a campaign paying for or counting a goal": "p202 goal campaign remove",
		"stop paying for a goal":                        "p202 goal campaign remove",
		"clean up my test clicks":                       "p202 click delete",
		"end a leaked key":                              "p202 user apikey delete",
		"remove a rule":                                 "p202 rotator rule-delete",
		"delete a rule":                                 "p202 rotator rule-delete",
		"remove a condition from a rule":                "p202 rotator rule-update",
	} {
		if got, err := quiet(query); err != nil || got != want {
			t.Errorf("%s --quiet: want %s, got %q (%v)", query, want, got, err)
		}
	}
	for _, query := range []string{
		"conversions by category", "subids by category", "preview a test click", "schedule click data", "category conversions", "archived experiments",
		"experiments without deleting", "do not delete campaign", "don't delete the campaign", "never delete old clicks",
	} {
		if got, err := quiet(query); err == nil && removesSomething(got) {
			t.Errorf("%s --quiet: printed %q", query, got)
		}
		if a := searchJSON(t, strings.Fields(query)...); a.GoodMatch && removesSomething(a.Results[0].Command) {
			t.Errorf("%s: %s is given as a good match", query, a.Results[0].Command)
		}
	}
	// Nor the other way round.
	for _, query := range []string{"remove a landing page from a redirector", "drop a losing offer from my redirector"} {
		if got, err := quiet(query); err == nil {
			t.Errorf("%s --quiet: printed %q", query, got)
		}
		if a := searchJSON(t, strings.Fields(query)...); a.GoodMatch || !strings.Contains(a.Hint, "The query asks to remove something, which the first does not") {
			t.Errorf("%s: %+v", query, a)
		}
	}
	// Each word that asks for any removal does.
	for _, word := range []string{"delete", "deleting", "remove", "erase", "revoke", "discard", "clear", "archive", "drop", "purge", "wipe", "wiping", "forget", "cancel"} {
		if !asksFor(&commandInfo{Path: "p202 x delete", Short: "Take x away"}, []string{word, "x"}) {
			t.Errorf("%q does not ask for a removal", word)
		}
	}
	// An agent reads JSON, so the reason is there too.
	if a := searchJSON(t, "preview", "my", "rotator", "rules"); a.GoodMatch || !strings.Contains(a.Hint, "The first removes something, which the query does not ask for") {
		t.Errorf("the JSON does not say why: %+v", a)
	}
}

// A query that asks for a new thing gets the command that makes it, whatever
// else it says; one that puts a thing there is somewhere, or has the words for
// something else, does not.
func TestSearchAnswersANewThingWithItsCreateCommand(t *testing.T) {
	setTestHome(t, t.TempDir())
	things := creatableThings(buildCommandTree(rootCmd))
	for query, want := range map[string]string{
		"could you create a rotator that sends Indian visitors to their own page": "p202 rotator create",
		"make a redirector that routes by isp":                                    "p202 rotator create",
		"build redirector \"Pop EU\" falling back to campaign 44":                 "p202 rotator create",
		"new client, new redirector: call it Acme Leads":                          "p202 rotator create",
		"we're moving to geo targeting, build us a redirector":                    "p202 rotator create",
		"let's add another redirector for phones, tablets and all":                "p202 rotator create",
		"make one redirector per region, starting with asia":                      "",
		"I need a tracking link for landing page 5":                               "p202 tracker create-with-url",
		"set up a webhook for new customers":                                      "p202 ltv webhooks create",
		"add a rotator rule for mobile clicks":                                    "p202 rotator rule-create",
		"add a campaign goal":                                                     "p202 goal create",
		"add a landing page to a rotator":                                         "",
		"add a campaign in a redirector":                                          "",
		"add a campaign on redirector 5":                                          "",
		"create a campaign report":                                                "",
		"new conversions today":                                                   "",
		"new conversions by country":                                              "",
		"new users in may":                                                        "",
		"i need conversions by country":                                           "",
		"create two campaigns":                                                    "p202 campaign create",
		"list my redirectors, then create a report":                               "",
		"This offer loses money. Set up a redirector to the one that earns":       "",
		"which redirector makes a profit":                                         "",
		"delete a redirector":                                                     "",
	} {
		got, _ := newThingAsked(strings.Fields(query), things)
		if got != want {
			t.Errorf("%s: asks for %q, want %q", query, got, want)
		}
		if a := searchJSON(t, strings.Fields(query)...); want != "" && (len(a.Results) == 0 || a.Results[0].Command != want) {
			t.Errorf("%s: want %s first, got %+v", query, want, a.Results)
		}
	}
	// A page or phrase word for word is still that task's.
	if a := searchJSON(t, "new", "redirect", "rule"); a.Results[0].Command != "p202 rotator rule-create" || !a.GoodMatch {
		t.Errorf("new redirect rule: got %+v", a.Results)
	}
}

// A command is found, and printed by --quiet, by its own words in any order,
// with another word for the verb.
func TestSearchFindsEveryCommandByItsOwnWords(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	verbs := map[string][]string{
		"create": {"create a %s", "add a %s"}, "update": {"update a %s", "edit a %s", "rename my %s"},
		"delete": {"delete a %s", "remove %s 5", "get rid of my %s"}, "get": {"get a %s", "show my %s"}, "list": {"list my %s", "show all %ss"},
	}
	asked := 0
	for _, c := range tree.Commands {
		names := strings.Fields(c.Path)
		last := len(names) - 1
		if !c.Runnable || last < 2 {
			continue
		}
		thing := strings.ReplaceAll(strings.Join(names[1:last], " "), "-", " ")
		if stemWord(thing) != thing {
			continue // "show my app postbacks" lists them
		}
		if asks := verbs[names[last]]; len(asks) > 0 {
			ask := asks[asked%len(asks)] // one each: a search takes 30 ms
			query := strings.TrimSuffix(fmt.Sprintf(ask, thing), "ys")
			if len(query) != len(fmt.Sprintf(ask, thing)) {
				query += "ies"
			}
			a := runSearch(tree, strings.Fields(query), 1)
			asked++
			if len(a.Results) == 0 || a.Results[0].Command != c.Path || quietRefusal(a) != "" {
				t.Errorf("%s: want %s, printed; got %+v (%s)", query, c.Path, a.Results, quietRefusal(a))
			}
		}
	}
	if asked < 80 {
		t.Errorf("asked %d queries, want at least 80: are the commands' names read?", asked)
	}
}

// --quiet prints the command each of these asks for, and no other for a wish
// about something there is.
func TestSearchPrintsTheCommandAskedFor(t *testing.T) {
	setTestHome(t, t.TempDir())
	for query, want := range map[string]string{
		"add a rule to a rotator":                 "p202 rotator rule-create",
		"add a rule to redirector 5":              "p202 rotator rule-create",
		"set rules":                               "p202 rotator set-rules",
		"remove a goal":                           "p202 goal delete",
		"remove a campaign":                       "p202 campaign delete",
		"remove a goal from a campaign":           "p202 goal campaign remove",
		"get rid of a click":                      "p202 click delete",
		"get rid of a user":                       "p202 user delete",
		"delete review plan 5":                    "p202 review-plan delete",
		"show my experiments":                     "p202 maxx experiment list",
		"show an experiment":                      "p202 maxx experiment get",
		"show my changes":                         "p202 change list",
		"edit a pixel":                            "p202 ppc-account pixel update",
		"rename a profile":                        "p202 config rename-profile",
		"rename a saved cli profile":              "p202 config rename-profile",
		"rename a key":                            "",
		"rename a campaign's landing page":        "p202 landing-page update",
		"new campaign for push traffic":           "p202 campaign create",
		"new conversion with revenue":             "p202 conversion create",
		"rename campaign 14":                      "p202 campaign update",
		"another campaign":                        "p202 campaign create",
		"change rule order":                       "p202 rotator set-rules",
		"repair traffic-source-owners system":     "p202 system traffic-source-owners repair",
		"edit an experiment":                      "p202 maxx experiment update",
		"create a customer alias":                 "p202 ltv customer alias add",
		"rule changes":                            "",
		"remove a rule from a rotator":            "p202 rotator rule-delete",
		"delete encoding 5 from an app":           "p202 app encoding delete",
		"delete an app from an encoding":          "",
		"delete an account from a traffic source": "p202 ppc-account delete",
		"delete a traffic source from an account": "",
		"show traffic from a source":              "",
		"delete my source traffic":                "",
		"delete traffic from a source":            "",
		"delete traffic source account 5":         "p202 ppc-account delete",
		"remove a campaign from a traffic source": "",
		"show my traffic sources":                 "p202 ppc-network list",
		"delete a campaign and its goal":          "",
		"delete campaigns with goals":             "",
		"delete campaigns by goal":                "",
		"delete an app's encodings":               "",
		"delete a run":                            "",
		"delete the campaign of a goal":           "",
		"show the roles of a user":                "",
		"show users by role":                      "",
		"show a campaign's goals":                 "",
		"get a user's roles":                      "p202 user get",
		"create a rotator with a rule":            "p202 rotator create",
		"create an app with an encoding":          "p202 app create",
		"campaign change":                         "",
		"how did my campaign change":              "",
		"can my campaign change":                  "",
		"undo an import":                          "p202 conversion undo-upload",
		"get rid of campaigns 41 and 42":          "p202 campaign delete",
		"p202 campaign delete 5":                  "p202 campaign delete",
		"how do i remove a goal":                  "p202 goal delete",
		"i want to delete a goal":                 "p202 goal delete",
		"remove a traffic source":                 "p202 ppc-network delete",
		"remove cost":                             "",
		"i need a tracker":                        "p202 tracker create",
		"i want a redirector to be renamed":       "p202 rotator update",
		"get app postbacks 5":                     "p202 app postbacks get",
		"set a goal":                              "",
		"undo a delete":                           "",
		"archive":                                 "",
		"enable isp lookup":                       "p202 system isp-lookup enable",
		"remove a campaign from a category":       "",
		"delete campaigns by category":            "",
		"delete a network":                        "",
		"remove category 5":                       "p202 aff-network delete",
		"rename a category":                       "p202 aff-network update",
		"show my categories":                      "p202 aff-network list",
		"roll back a delete":                      "",
		"roll back an extension":                  "p202 extension rollback",
		"undo an extension upgrade":               "p202 extension rollback",
		"roll back an update":                     "",
		"roll back a campaign":                    "",
		"roll back a url change":                  "p202 campaign replace-url",
		"delete a list":                           "",
		"run a sync":                              "",
		"disable a sync":                          "",
		"upload conversions":                      "",
		"show postbacks":                          "",
		"new conversions":                         "",
		"did my campaign change":                  "",
		"campaign changes":                        "",
		"rotator changes":                         "",
		"show changes":                            "p202 change list",
		"i need a rule on my rotator":             "",
		"add one more rule to a rotator":          "",
		"should i delete a campaign":              "",
		"should i merge customers":                "",
		"get my campaigns":                        "p202 campaign list",
		"view my goals":                           "p202 goal list",
		"display a campaign":                      "p202 campaign get",
		"delete campaigns without clicks":         "",
		"delete a category":                       "p202 aff-network delete",
		"update criteria on redirector rule 5":    "",
		"delete one of the destinations in my redirector's US rule": "p202 rotator rule-update",
		"cannot delete a campaign":                                  "",
		"delete":                                                    "",
		"remove":                                                    "",
		"remove campaigns 41 and 42":                                "p202 campaign delete",
		"show clicks 5":                                             "p202 click list",
		"revert an upload":                                          "p202 conversion undo-upload",
		"roll back a revenue upload":                                "p202 conversion undo-upload",
		"clean old click data":                                      "p202 system retention delete-before",
		"drop a pixel on my thank you page":                         "p202 conversion pixel",
		"report by country":                                         "p202 report breakdown",
		"i want a customer erased":                                  "p202 ltv customer erase",
		"i want no goal":                                            "",
		"i want a goal to pay 5 dollars on campaign 3":              "p202 goal campaign set",
		"i want a company to merge into another":                    "p202 ltv company merge",
		"i want a webhook to stop firing":                           "",
		"i need an api key for user 3 deleted":                      "",
		"i need a landing page to be deleted":                       "",
		"i need a redirector to be deleted":                         "",
		"clicks by campaign":                                        "p202 report breakdown",
		"what can i pay for a click":                                "p202 report bids",
		"lifetime value of a cohort":                                "p202 ltv curves",
		"chatgpt ads spend for a campaign":                          "p202 ad-campaign spend",
		"chatgpt ads campaign spend":                                "p202 ad-campaign spend",
		"i want a campaign and its clicks":                          "",
		"make landing page 5 the default for redirector 9":          "",
		"which tracking links go through redirector 5":              "",
		"add a destination to a rotator rule":                       "",
	} {
		stdout, _, err := executeCommand(append([]string{"search", "--quiet"}, strings.Fields(query)...)...)
		if want == "" && err == nil {
			t.Errorf("%s: want none printed, got %q", query, stdout)
		} else if want != "" && stdout != want+"\n" {
			t.Errorf("%s: want %s, got %q (%v)", query, want, stdout, err)
		}
	}
}

// The words around the thing asked for, one by one.
func TestTheWordsAroundANewThing(t *testing.T) {
	things := []creatable{{words: []string{"campaign"}, command: "p202 campaign create"}}
	asks := func(query string, want bool) {
		t.Helper()
		if got, _ := newThingAsked(strings.Fields(query), things); (got != "") != want {
			t.Errorf("%s: asks for a new campaign %v, want %v", query, !want, want)
		}
	}
	for _, w := range []string{"for", "with", "without", "that", "which", "where", "whose", "to", "so", "and", "called", "named",
		"on", "in", "at", "using", "please", "today", "now", "when", "before"} {
		asks("create a campaign "+w+" us", true)
	}
	for _, w := range []string{"to", "in", "on"} {
		asks("add a campaign "+w+" the rotator", false)
	}
	for _, w := range []string{"to", "and", "in", "on", "at"} {
		asks("i need a campaign "+w+" 5", false)
	}
	for _, w := range []string{"a", "an", "another", "new", "two", "three", "several", "more", "one", "me a", "us a"} {
		asks("make "+w+" geo campaign", true)
	}
	for _, w := range []string{"let's", "we'll", "help me", "now", "also", "please", "can you"} {
		asks(w+" create a campaign", true)
	}
	for _, w := range []string{"i need", "we need", "please want", "i want"} {
		asks(w+" a campaign", true)
	}
	for _, query := range []string{"do i need a campaign", "i need the campaign", "i need a campaign removed", "create a campaign report", "campaign create a", "new campaigns", ""} {
		asks(query, false)
	}
}

// A rule is taken out by its own command, never by a new set of all of them.
func TestSearchTakesOutOneRule(t *testing.T) {
	setTestHome(t, t.TempDir())
	if a := searchJSON(t, strings.Fields("rule 52 is obsolete, delete it")...); a.Results[0].Command != "p202 rotator rule-delete" {
		t.Errorf("rule 52 is obsolete, delete it: want rule-delete first, got %+v", a.Results)
	}
	if a := searchJSON(t, strings.Fields("erase rotator rule 5")...); a.GoodMatch {
		t.Errorf("erase rotator rule 5: got %s as a good match", a.Results[0].Command)
	}
}

// Words two commands share name neither, unless one is written out.
func TestWordsOfTwoCommandsNameNeither(t *testing.T) {
	tree := commandTree{Commands: []commandInfo{{Path: "p202 app postbacks list", Runnable: true}, {Path: "p202 app postback list", Runnable: true}}}
	if got := commandNamed(tree, "list app postbacks", searchQueryTerms([]string{"list", "app", "postbacks"})); got != "" {
		t.Errorf("list app postbacks: got %q, want none", got)
	}
	if got := commandNamed(tree, "app postback list", searchQueryTerms([]string{"app", "postback", "list"})); got != "p202 app postback list" {
		t.Errorf("app postback list: got %q", got)
	}
}

// A question names no command, and asks for no removal.
func TestAQuestionNamesNoCommand(t *testing.T) {
	campaign := commandInfo{Path: "p202 campaign delete", Short: "Delete a campaign", Runnable: true}
	tree := commandTree{Commands: []commandInfo{campaign}}
	for _, w := range []string{"did", "do", "does", "is", "are", "was", "were", "has", "have", "should", "what", "which", "why", "when", "who"} {
		words := strings.Fields(w + " delete campaign")
		if got := commandNamed(tree, strings.Join(words, " "), searchQueryTerms(words)); got != "" {
			t.Errorf("%s: got %q", words, got)
		}
		if asksFor(&campaign, words) {
			t.Errorf("%s: asks for a removal", words)
		}
	}
	for _, query := range []string{"delete campaign", "delete a campaign", "delete the campaign", "delete my campaign", "delete our campaigns", "delete all campaigns",
		"delete every campaign", "delete each campaign", "delete some campaigns", "delete me an campaign", "please delete us a campaign", "delete campaign from", "delete to campaign",
		"delete on campaign", "p202 delete campaign", "let's delete a campaign", "help me delete a campaign", "how to delete a campaign", "how do i delete a campaign", "how can we delete a campaign",
		"can you delete a campaign", "could you please delete a campaign", "would you delete a campaign", "will you delete a campaign", "i want to delete a campaign", "we need to delete a campaign",
		"i would like to delete a campaign", "delete campaigns 4 and 5"} {
		if got := commandNamed(tree, query, []string{"delete", "campaign"}); got != campaign.Path {
			t.Errorf("%s: got %q, want the command named", query, got)
		}
	}
	for _, w := range []string{"with", "by", "and", "of", "for", "in", "without", "or", "at", "as", "about", "into"} {
		if got := commandNamed(tree, "delete campaign "+w, searchQueryTerms([]string{"delete", "campaign", w})); got != "" {
			t.Errorf("delete campaign %s: got %q", w, got)
		}
	}
}

// A word that turns a removal down.
func TestARefusalAsksForNoRemoval(t *testing.T) {
	removal := &commandInfo{Path: "p202 campaign delete", Short: "Delete a campaign"}
	if !asksFor(removal, []string{"delete", "it"}) {
		t.Error("delete it: want a removal asked for")
	}
	for _, w := range []string{"not", "don't", "dont", "never", "cannot", "can't", "cant", "shouldn't", "without", "avoid", "prevent", "restore", "recover"} {
		if asksFor(removal, []string{w, "delete", "it"}) {
			t.Errorf("%s delete it: want no removal asked for", w)
		}
	}
}

// What the words of the phrases for a redirector took from other commands, or
// lost, while they were chosen.
func TestSearchForARedirectorTakesNothingFromTheRest(t *testing.T) {
	setTestHome(t, t.TempDir())
	for query, want := range map[string]string{
		"add a redirector with two destinations":         "p202 rotator create",
		"i need a redirector with a default destination": "p202 rotator create",
		"get a redirector and its routing rules by id":   "p202 rotator get",
		"list redirectors":                               "p202 rotator list",
		"what build is this":                             "p202 system info",
		"remove a criterion from a rule":                 "p202 rotator rule-update",
		"clear a campaign's economics":                   "p202 campaign economics set",
	} {
		if a := searchJSON(t, strings.Fields(query)...); len(a.Results) == 0 || a.Results[0].Command != want || !a.GoodMatch {
			t.Errorf("%s: want %s first as a good match, got %+v", query, want, a.Results)
		}
	}
	for query, not := range map[string]string{
		"add a split": "p202 rotator create", "split new traffic": "p202 rotator create", "redirector clicks": "p202 rotator create",
		"create two campaigns":     "p202 rotator create",
		"which build am i running": "p202 ltv subscription upsert", "make a payment": "p202 ltv offer-tests pause",
	} {
		if a := searchJSON(t, strings.Fields(query)...); len(a.Results) == 0 || a.Results[0].Command == not {
			t.Errorf("%s: %s is first", query, not)
		}
	}
	if stdout, _, err := executeCommand("search", "--quiet", "redirector", "default", "destination"); err == nil {
		t.Errorf("redirector default destination --quiet: printed %q", stdout)
	}
}

// A command's own name finds it.
func TestSearchPutsTheCommandNamedFirst(t *testing.T) {
	setTestHome(t, t.TempDir())
	names := 0
	tree := buildCommandTree(rootCmd)
	for _, c := range tree.Commands {
		words := strings.Fields(strings.TrimPrefix(c.Path, "p202 "))
		if !c.Runnable || len(words) < 2 {
			continue
		}
		names++
		if a := runSearch(tree, words, 5); len(a.Results) == 0 || a.Results[0].Command != c.Path || !a.GoodMatch {
			t.Errorf("%s: want it first as a good match, got %+v", c.Path, a.Results)
		}
		if names == 60 && testing.Short() {
			break
		}
	}
	if names < 60 {
		t.Errorf("only %d names searched", names)
	}
}

// A command named create with no task is found only by its own words, and
// "add a <thing>" names the thing's list page instead.
func TestEveryCreateCommandHasASearchTask(t *testing.T) {
	walked := 0
	seen := map[string]bool{}
	for _, c := range buildCommandTree(rootCmd).Commands {
		if !c.Runnable || !strings.HasSuffix(c.Path, " create") {
			continue
		}
		walked++
		seen[c.Path] = true
		phrases := 0
		for _, task := range c.Tasks {
			phrases += len(task.Phrases)
		}
		reason, exempt := createCommandsWithoutATask[c.Path]
		switch {
		case phrases == 0 && !exempt:
			t.Errorf("%s has no task phrase: add one to searchTasks saying how people ask for a new one, or list it in createCommandsWithoutATask with why", c.Path)
		case phrases > 0 && exempt:
			t.Errorf("%s has a task now; remove it from createCommandsWithoutATask (%s)", c.Path, reason)
		}
	}
	for path := range createCommandsWithoutATask {
		if !seen[path] {
			t.Errorf("createCommandsWithoutATask lists %s, which is no create command", path)
		}
	}
	if walked < 25 {
		t.Fatalf("walked %d create commands: the tree or the filter no longer finds them", walked)
	}
}

// A page with no command is answered with where it is done, not with the
// nearest command.
func TestSearchNamesPagesWithNoCommand(t *testing.T) {
	setTestHome(t, t.TempDir())
	for query, want := range map[string]string{
		"watch tv202": `No p202 command does what the web UI's "Watch TV202" page does`,
		"hot deals":   `the web UI's "Hot Deals & Discounts" page`,
		"upgrade":     `No p202 command for "upgrade": upgrades run from the web UI's upgrade page.`,
	} {
		message, hint := searchFails(t, strings.Fields(query)...)
		if !strings.Contains(message, want) || hint == "" {
			t.Errorf("%q: %q / %q", query, message, hint)
		}
	}
	if _, hint := searchFails(t, "upgrade"); !strings.Contains(hint, "p202 system info") {
		t.Errorf("upgrade: hint %q should name p202 system info", hint)
	}
	// Reaching a page with no command through a synonym and a prefix is not
	// naming it: "server" → install upgrade, "up" → upgrade. This answered
	// that the CLI cannot do what `system health` does.
	// (Where `system health` ranks for it is the ranker's question; "up"
	// begins upload, update and upgrade. The refusal was the bug.)
	a := searchJSON(t, "is", "the", "server", "up")
	if len(a.Results) == 0 {
		t.Errorf("is the server up: refused, or nothing: %+v", a)
	}
}

func TestSearchFoldsShortPluralsCompoundsAndStemmedStopwords(t *testing.T) {
	for query, want := range map[string][]string{
		"IPs and ads":               {"ip", "ad"},
		"real-time traffic":         {"realtime", "traffic"},
		"real time clicks":          {"realtime", "click"},
		"sign-in attempts":          {"signin", "attempt"},
		"sub ids":                   {"subid"},
		"what's this":               nil, // "this" was kept as "thi"; the "s" of what's is no word
		"does the key have a scope": {"key", "scope"},
	} {
		if got := searchQueryTerms(strings.Fields(query)); !reflect.DeepEqual(got, want) {
			t.Errorf("%q: terms %v, want %v", query, got, want)
		}
	}
	// "IPs" found nothing at all: three-letter plurals were not folded.
	setTestHome(t, t.TempDir())
	if r, a, ok := topResult(buildCommandTree(rootCmd), "IPs"); !ok || r.commandLine() != "p202 report breakdown --breakdown ip" {
		t.Errorf("IPs: %q (results %v)", r.commandLine(), a.Results)
	}
}

// `p202 commands --json` carries the tasks, so an agent that loads the tree
// instead of searching finds the same command lines and pages.
func TestCommandsJSONListsTasks(t *testing.T) {
	setTestHome(t, t.TempDir())
	stdout, _, err := executeCommand("commands", "--json")
	if err != nil {
		t.Fatal(err)
	}
	var tree commandTree
	if err := json.Unmarshal([]byte(stdout), &tree); err != nil {
		t.Fatal(err)
	}
	var spy *taskInfo
	for _, c := range tree.Commands {
		if c.Path == "p202 click list" {
			for i := range c.Tasks {
				if c.Tasks[i].Run == "p202 click list --follow" {
					spy = &c.Tasks[i]
				}
			}
		}
	}
	if spy == nil || !reflect.DeepEqual(spy.UIPages, []string{"Spy"}) || len(spy.Phrases) == 0 {
		t.Errorf("click list's Spy task: %+v", spy)
	}
	var notInCLI []string
	for _, t := range tree.NotInCLI {
		notInCLI = append(notInCLI, t.UIPages...)
	}
	sort.Strings(notInCLI)
	if !containsString(notInCLI, "Watch TV202") || !containsString(notInCLI, "Help") {
		t.Errorf("not_in_cli pages: %v", notInCLI)
	}
	stdout, _, err = executeCommand("commands", "click", "--json")
	if err != nil || strings.Contains(stdout, "not_in_cli") {
		t.Errorf("a subtree lists no pages without commands: %v\n%s", err, stdout)
	}
	// --ndjson ends with the pages no command does, one line.
	stdout, _, err = executeCommand("commands", "--ndjson")
	lines := strings.Split(strings.TrimSpace(stdout), "\n")
	var last map[string][]taskInfo
	if err != nil || json.Unmarshal([]byte(lines[len(lines)-1]), &last) != nil || len(last["not_in_cli"]) == 0 {
		t.Errorf("--ndjson: last line %q (%v)", lines[len(lines)-1], err)
	}
}

// Each app's phrase suggests the install for that app, not another's.
func TestSearchConnectsTheAppNamed(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	for q, want := range map[string]string{
		"connect claude":      "p202 mcp install --client claude-desktop",
		"connect claude code": "p202 mcp install --client claude-code",
		"connect cursor":      "p202 mcp install --client cursor",
		"connect codex":       "p202 mcp install --client codex",
	} {
		r, a, ok := topResult(tree, q)
		if !ok || r.commandLine() != want {
			t.Errorf("%q: want %q first, got %q (results %+v)", q, want, r.commandLine(), a.Results)
		}
	}
}
