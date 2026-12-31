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

// Floors, not a list of cases: every rebuild of the index moves a few near
// ties either way, so an exact list would fail each time a command is added.
// This index finds 112 of the 154 first and 135 in the first three; it was 117
// and 139 of 152 before a request to read was answered with reads first. The
// floors are three under.
const (
	evalAsksFirstFloor = 109
	evalAsksThreeFloor = 132
	evalAsksMeasured   = 154
)

// Search ranks CLI commands. "mcp call <tool>" has one positional argument
// that the agent eval checks when it runs the tool. Credit the command only
// when Cobra resolves the call and the catalog recognizes that argument.
func matchesSearchEvalCommand(r searchResult, pattern string) bool {
	words := strings.Fields(pattern)
	if len(words) >= 2 && words[0] == "mcp" && words[1] == "call" {
		cmd, args, err := rootCmd.Find(words)
		if err != nil || cmd != mcpCallCmd || cmd.CommandPath() != r.Command || len(words) != 3 || cmd.ValidateArgs(args) != nil {
			return false
		}
		if _, ok := findMCPSpec(args[0]); !ok {
			return false
		}
		return r.commandLine() == r.Command || strings.HasPrefix(r.Try+" ", r.Command+" "+args[0]+" ")
	}
	return strings.Contains(r.commandLine(), pattern) || strings.Contains(r.Command+" ", pattern)
}

func TestSearchEvalMatchesOnlyResolvedMCPCalls(t *testing.T) {
	for _, tc := range []struct {
		result, try, pattern string
		match                bool
	}{
		{"p202 mcp call", "", "mcp call campaign_delete", true},
		{"p202 mcp call", "", "mcp call review_plan_get", true},
		{"p202 mcp call", "p202 mcp call campaign_list --input {}", "mcp call campaign_list", true},
		{"p202 mcp call", "", "mcp bogus campaign_delete", false},
		{"p202 mcp call", "", "mcp call", false},
		{"p202 mcp call", "", "mcp call unknown_tool", false},
		{"p202 mcp call", "", "mcp call campaign_delete extra", false},
		{"p202 mcp call", "", "mcp call campaign_delete --input {}", false},
		{"p202 mcp", "", "mcp call campaign_delete", false},
		{"p202 campaign delete", "", "mcp call campaign_delete", false},
		{"p202 mcp call", "p202 mcp call campaign_list", "mcp call campaign_delete", false},
		{"p202 mcp call", "p202 mcp call campaign_delete_more", "mcp call campaign_delete", false},
		{"p202 click list", "", "click list --follow", false},
		{"p202 click list", "p202 click list --follow", "click list --follow", true},
	} {
		if got := matchesSearchEvalCommand(searchResult{Command: tc.result, Try: tc.try}, tc.pattern); got != tc.match {
			t.Errorf("%q (try %q) matching %q = %v, want %v", tc.result, tc.try, tc.pattern, got, tc.match)
		}
	}
}

// The agent-eval asks are what an agent is actually asked, each with the
// command that answers it: a measure of search that its own author did not
// write the queries for. Never copy an ask into searchdata/: that would teach
// the one ask.
func TestSearchFindsTheEvalAsksCommand(t *testing.T) {
	setTestHome(t, t.TempDir())
	tree := buildCommandTree(rootCmd)
	cases, err := eval.LoadCases(repoPath("tests", "fixtures", "agent-eval", "cases"))
	if err != nil {
		t.Fatal(err)
	}
	checked, found, three := 0, 0, 0
	var missed []string
	for _, c := range cases {
		// Only the patterns that name a command say what search should
		// find; a flag alone (--staged) does not, nor does "mcp", which is
		// how the task is asked and not what answers it.
		var commands []string
		for _, p := range c.Expected.RunsOneOf {
			if p = strings.TrimSpace(p); !strings.HasPrefix(p, "-") && p != "mcp" {
				commands = append(commands, p)
			}
		}
		if len(commands) == 0 {
			continue
		}
		checked++
		// The first candidate, confident or not: an agent reads the list.
		a := runSearch(tree, strings.Fields(c.Ask), 10)
		rank := 0
		for i, r := range a.Results {
			for _, p := range commands {
				if rank == 0 && matchesSearchEvalCommand(r, p) {
					rank = i + 1
				}
			}
		}
		if rank == 1 {
			found++
		} else {
			got := "nothing"
			if len(a.Results) > 0 {
				got = a.Results[0].Command
			}
			missed = append(missed, fmt.Sprintf("%s: want one of %v, ranked %d (0: not in ten), first %s", c.ID, commands, rank, got))
		}
		if rank > 0 && rank <= 3 {
			three++
		}
	}
	if checked < 30 {
		t.Fatalf("checked %d cases: the loader or the filter no longer reads the cases", checked)
	}
	t.Logf("%d of %d asks find their command first, %d in the first three; the rest:\n%s", found, checked, three, strings.Join(missed, "\n"))
	// The floors are shares of the cases there were, so a new case counts.
	if found*evalAsksMeasured < evalAsksFirstFloor*checked || three*evalAsksMeasured < evalAsksThreeFloor*checked {
		t.Errorf("%d of %d asks find their command first and %d in the first three, under %d and %d of %d: add ways of asking for the missed tasks to searchdata/, never the asks themselves", found, checked, three, evalAsksFirstFloor, evalAsksThreeFloor, evalAsksMeasured)
	}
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

// The rotator page's words, and "rename" with each thing that has a name,
// list their command among the first three. --quiet prints it or nothing.
func TestSearchFindsARotatorCommandByThePagesWords(t *testing.T) {
	setTestHome(t, t.TempDir())
	for query, want := range map[string]string{
		"redirector":                                     "p202 rotator list",
		"show my redirectors":                            "p202 rotator list",
		"redirector with destinations":                   "p202 rotator create",
		"add redirector":                                 "p202 rotator create",
		"rename a redirector":                            "p202 rotator update",
		"set the redirector default":                     "p202 rotator update",
		"set up a redirector":                            "p202 rotator create",
		"make a redirector":                              "p202 rotator create",
		"build a rotator":                                "p202 rotator create",
		"get rid of my redirector":                       "p202 rotator delete",
		"get rid of a redirect rule":                     "p202 rotator rule-delete",
		"rename a rotator":                               "p202 rotator update",
		"edit a redirector":                              "p202 rotator update",
		"change my rotator":                              "p202 rotator update",
		"remove the redirector":                          "p202 rotator delete",
		"delete a rotator":                               "p202 rotator delete",
		"add a redirect rule":                            "p202 rotator rule-create",
		"edit the redirect rule":                         "p202 rotator rule-update",
		"edit a redirector rule":                         "p202 rotator rule-update",
		"which rule would a visitor match":               "p202 rotator test",
		"rename a redirect rule":                         "p202 rotator rule-update",
		"rename a rotator rule":                          "p202 rotator rule-update",
		"rename a rule":                                  "p202 rotator rule-update",
		"remove the redirect rule":                       "p202 rotator rule-delete",
		"remove a redirector rule":                       "p202 rotator rule-delete",
		"delete the redirector rule":                     "p202 rotator rule-delete",
		"delete a redirect rule":                         "p202 rotator rule-delete",
		"delete a rotator rule":                          "p202 rotator rule-delete",
		"remove a condition from a redirect rule":        "p202 rotator rule-update",
		"rename a destination":                           "p202 destination update",
		"add a rule to a rotator":                        "p202 rotator rule-create",
		"add a rule to the redirector":                   "p202 rotator rule-create",
		"add a rule to redirector 3":                     "p202 rotator rule-create",
		"add another rule to redirector 3":               "p202 rotator rule-create",
		"set rotator rules":                              "p202 rotator set-rules",
		"set redirector rules":                           "p202 rotator set-rules",
		"set the redirector rules":                       "p202 rotator set-rules",
		"set the rules of a rotator":                     "p202 rotator set-rules",
		"set the rules of a redirector":                  "p202 rotator set-rules",
		"delete the rule 41 in my redirector":            "p202 rotator rule-delete",
		"rename a campaign":                              "p202 campaign update",
		"rename my landing page":                         "p202 landing-page update",
		"rename a traffic source":                        "p202 ppc-network update",
		"rename a category":                              "p202 aff-network update",
		"rename the text ad":                             "p202 text-ad update",
		"rename a goal":                                  "p202 goal update",
		"rename an experiment":                           "p202 maxx experiment update",
		"rename an app":                                  "p202 app update",
		"rename a model":                                 "p202 attribution model update",
		"rename a company":                               "p202 ltv company update",
		"rename a customer":                              "p202 ltv customer update",
		"rename a user":                                  "p202 user update",
		"rename a review plan":                           "p202 review-plan update",
		"rename a forecast event":                        "p202 forecast-event update",
		"rename a product":                               "p202 ltv product update",
		"rename a custom variable":                       "p202 ppc-network variable update",
		"rename a postback":                              "p202 conversion saved-postback update",
		"rename traffic source 3 to Bing Ads":            "p202 ppc-network update",
		"rename affiliate network 2 to ClickBank EU":     "p202 aff-network update",
		"rename the cli profile old to new":              "p202 config rename-profile",
		"add a rule to redirector 5":                     "p202 rotator rule-create",
		"set rules":                                      "p202 rotator set-rules",
		"rename a profile":                               "p202 config rename-profile",
		"rename a saved cli profile":                     "p202 config rename-profile",
		"rename a campaign's landing page":               "p202 landing-page update",
		"rename campaign 14":                             "p202 campaign update",
		"change rule order":                              "p202 rotator set-rules",
		"remove a rule from a rotator":                   "p202 rotator rule-delete",
		"create a rotator with a rule":                   "p202 rotator create",
		"add a redirector with two destinations":         "p202 rotator create",
		"i need a redirector with a default destination": "p202 rotator create",
		"get a redirector and its routing rules by id":   "p202 rotator get",
		"list redirectors":                               "p202 rotator list",
		"create two campaigns":                           "p202 campaign create",
	} {
		words := strings.Fields(query)
		found := false
		for i, r := range searchJSON(t, words...).Results {
			found = found || i < 3 && r.Command == want
		}
		if !found {
			t.Errorf("%s: want %s among the first three", query, want)
		}
		if stdout, _, err := executeCommand(append([]string{"search", "--quiet"}, words...)...); err == nil && stdout != want+"\n" {
			t.Errorf("%s --quiet: want %s or no answer, got %q", query, want, stdout)
		}
	}
}

// A request that is a question, names a condition, or asks for a thing no
// command takes away gets no removal as a confident answer, nor by --quiet.
func TestSearchAnswersNoRemovalToWhatIsNoOrder(t *testing.T) {
	setTestHome(t, t.TempDir())
	for _, query := range []string{
		"delete an app from an encoding",
		"delete a traffic source from an account",
		"delete my source traffic",
		"delete traffic from a source",
		"remove a campaign from a traffic source",
		"delete a campaign and its goal",
		"delete campaigns with goals",
		"delete campaigns by goal",
		"delete an app's encodings",
		"delete a run",
		"delete the campaign of a goal",
		"remove cost",
		"undo a delete",
		"archive",
		"remove a campaign from a category",
		"delete campaigns by category",
		"delete a network",
		"roll back a delete",
		"roll back an update",
		"roll back a campaign",
		"delete a list",
		"disable a sync",
		"should i delete a campaign",
		"should i merge customers",
		"delete campaigns without clicks",
		"cannot delete a campaign",
		"delete",
		"remove",
		"i want no goal",
		"i want a webhook to stop firing",
		"i need an api key for user 3 deleted",
		"i need a landing page to be deleted",
		"i need a redirector to be deleted",
		"rename a visitor",
		"rename a conversion",
		"rename a webhook",
		"rename a segment",
		"make a payment",
	} {
		words := strings.Fields(query)
		if a := searchJSON(t, words...); a.GoodMatch && takesAway(a.Results[0].Command) {
			t.Errorf("%s: %s is given as a good match", query, a.Results[0].Command)
		}
		if stdout, _, err := executeCommand(append([]string{"search", "--quiet"}, words...)...); err == nil && takesAway(strings.TrimSpace(stdout)) {
			t.Errorf("%s --quiet: printed %q", query, stdout)
		}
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
