package cmd

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

// A command whose own name has a word for taking away is one that
// search_action.go knows as that: a new "goal cancel" fails here until it is.
func TestEveryCommandThatTakesAwayIsKnownAsOne(t *testing.T) {
	words := map[string]bool{"cancel": true, "stop": true, "disconnect": true, "wipe": true, "purge": true, "drop": true, "reject": true}
	for w := range deleteVerbs {
		words[w] = true
	}
	for w := range stopVerbs {
		words[w] = true
	}
	checked := 0
	for _, c := range searchIndexCommands() {
		says := false
		for _, v := range commandVerbs(c) {
			says = says || words[v]
		}
		if says {
			checked++
		}
		if says != takesAway(c) {
			t.Errorf("%s: its name says it takes something away: %v; search_action.go says %v", c, says, takesAway(c))
		}
	}
	if checked < 40 {
		t.Fatalf("%d commands that take something away: the names are no longer read", checked)
	}
}

// A request to add or turn on a thing never gets a command that takes one
// away first, for every thing the CLI can delete, however it is put.
func TestSearchNeverAnswersAnAddWithADelete(t *testing.T) {
	tree := buildCommandTree(rootCmd)
	asked := 0
	for _, c := range searchIndexCommands() {
		if !takesAway(c) {
			continue
		}
		path := strings.Fields(c)[1:]
		thing := strings.ReplaceAll(strings.Join(path[:len(path)-1], " "), "-", " ")
		if thing == "" {
			continue
		}
		for _, form := range []string{"add a %", "add % 12", "create a new %", "connect my %", "set up a %", "turn on %", "please add another %", "i want to add a %", "can you create %", "new %", "restore the %"} {
			q := strings.ReplaceAll(form, "%", thing)
			asked++
			a := runSearch(tree, strings.Fields(q), 1)
			if len(a.Results) > 0 && takesAway(a.Results[0].Command) {
				t.Errorf("%q finds %s first", q, a.Results[0].Command)
			}
		}
	}
	if asked < 400 {
		t.Fatalf("%d requests asked: the commands are no longer read", asked)
	}
}

// Asking to delete a thing does find its delete.
func TestSearchStillFindsADelete(t *testing.T) {
	tree := buildCommandTree(rootCmd)
	for _, c := range searchIndexCommands() {
		if !strings.HasSuffix(c, " delete") {
			continue
		}
		path := strings.Fields(c)[1:]
		thing := strings.ReplaceAll(strings.Join(path[:len(path)-1], " "), "-", " ")
		for _, q := range []string{"delete " + thing + " 12", "remove a " + thing} {
			a := runSearch(tree, strings.Fields(q), 3)
			if rankOf(a, c) == 0 {
				t.Errorf("%q: %s is not in the first three: %v", q, c, a.Results)
			}
			if len(a.Results) > 0 && makes(a.Results[0].Command, false) {
				t.Errorf("%q finds %s first", q, a.Results[0].Command)
			}
		}
	}
}

func TestStatedActions(t *testing.T) {
	for query, want := range map[string]struct {
		opens         requestAction
		takes, spares bool
	}{
		"add a campaign":                             {actionMake, false, false},
		"please help me set up a rotator":            {actionMake, false, false},
		"turn the filter back on":                    {actionMake, false, false},
		"delete tracker 9":                           {actionDelete, true, false},
		"take the old app off the list":              {actionDelete, true, false},
		"turn it off":                                {actionStop, true, false},
		"pausing campaign 3":                         {actionStop, true, false},
		"don't delete the model, make it inactive":   {actionUnknown, false, true},
		"archive it without deleting it":             {actionStop, true, true},
		"someone added this by mistake, get it gone": {actionUnknown, true, false},
		"no, throw that change away":                 {actionDelete, true, false},
		"there is no need to delete it":              {actionUnknown, false, true},
		"clicks by country":                          {actionUnknown, false, false},
	} {
		opens, takes, spares := statedActions(searchTokens(query))
		if opens != want.opens || takes != want.takes || spares != want.spares {
			t.Errorf("%q: opens %v, takes %v, spares %v; want %+v", query, opens, takes, spares, want)
		}
	}
}

func TestKeepActionInCharge(t *testing.T) {
	ranking := func(cs ...string) []tableScore {
		var out []tableScore
		for i, c := range cs {
			out = append(out, tableScore{command: "p202 " + c, score: 10 - float64(i)})
		}
		return out
	}
	for _, c := range []struct{ query, want string }{
		{"add a goal", "p202 goal create"},
		{"delete a goal", "p202 goal delete"},
		{"don't delete the goal", "p202 goal create"},
		{"the goal", "p202 goal create"}, // no word asks to take it away, and the lead is small
	} {
		r := ranking("goal delete", "goal create", "goal list")
		keepActionInCharge(r, searchTokens(c.query))
		if r[0].command != c.want || len(r) != 3 {
			t.Errorf("%q: %v, want %s first", c.query, r, c.want)
		}
	}
	r := ranking("change apply", "change discard")
	if keepActionInCharge(r, searchTokens("no, throw away that change")); r[0].command != "p202 change discard" {
		t.Errorf("a change to throw away is not applied: %v", r)
	}
	// A delete that leads by far stays: the words may say it another way.
	r = ranking("goal delete", "x list", "goal create")
	r[1].score, r[2].score = 5, 4
	keepActionInCharge(r, searchTokens("the goal has to go"))
	if r[0].command != "p202 goal delete" {
		t.Errorf("a clear lead: %v", r)
	}
	r = ranking("goal delete", "x list", "goal create")
	r[1].score, r[2].score = 5, 4
	keepActionInCharge(r, searchTokens("do not delete the goal"))
	if r[0].command != "p202 x list" {
		t.Errorf("a delete the words rule out, by however much it leads: %v", r)
	}
	r = ranking("goal create", "x list", "goal delete")
	keepActionInCharge(r, searchTokens("remove the goal"))
	if r[0].command != "p202 goal delete" || r[1].command != "p202 goal create" || r[2].command != "p202 x list" {
		t.Errorf("the delete beside a create goes ahead of it, the rest keep their order: %v", r)
	}
}

// A command that takes something away is never a sure answer to words that do
// not ask for that.
func TestSearchIsNeverSureOfADeleteNobodyAskedFor(t *testing.T) {
	tree := buildCommandTree(rootCmd)
	for _, c := range searchIndexCommands() {
		if !takesAway(c) {
			continue
		}
		path := strings.Fields(c)[1:]
		q := strings.ReplaceAll(strings.Join(path[:len(path)-1], " "), "-", " ")
		if _, takes, _ := statedActions(searchTokens(q)); takes || q == "" {
			continue
		}
		a := runSearch(tree, strings.Fields(q), 1)
		if a.GoodMatch && len(a.Results) > 0 && takesAway(a.Results[0].Command) {
			t.Errorf("%q: sure of %s", q, a.Results[0].Command)
		}
	}
}

// Requests no command does get candidates, but almost never a sure answer.
func TestSearchIsRarelySureOfARequestNoCommandDoes(t *testing.T) {
	b, err := os.ReadFile(filepath.Join("testdata", "search_no_command.txt"))
	if err != nil {
		t.Fatal(err)
	}
	// 1 to 3 of the 76, over rebuilds of the index with and without a few
	// commands more.
	const most = 5
	tree := buildCommandTree(rootCmd)
	asked, sure := 0, []string{}
	for _, q := range strings.Split(string(b), "\n") {
		if q == "" || strings.HasPrefix(q, "#") {
			continue
		}
		asked++
		if a := runSearch(tree, strings.Fields(q), 1); a.GoodMatch {
			sure = append(sure, q+" -> "+a.Results[0].Command)
		}
	}
	if asked < 70 {
		t.Fatalf("%d requests read", asked)
	}
	if len(sure) > most {
		t.Errorf("sure of %d of %d requests no command does, want at most %d: %q", len(sure), asked, most, sure)
	}
}
