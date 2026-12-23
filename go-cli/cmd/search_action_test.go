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

// takeAwayThings are the things the CLI can take away, in words, by command.
func takeAwayThings(t *testing.T) map[string]string {
	t.Helper()
	out := map[string]string{}
	for _, c := range searchIndexCommands() {
		if path := strings.Fields(c)[1:]; takesAway(c) && len(path) > 1 {
			out[c] = strings.ReplaceAll(strings.Join(path[:len(path)-1], " "), "-", " ")
		}
	}
	if len(out) < 40 {
		t.Fatalf("%d commands that take something away: the names are no longer read", len(out))
	}
	return out
}

// A request that says not to delete never gets a delete first, however it
// says so, and one that adds a thing and takes another away is never sure of
// the taking away.
func TestSearchNeverAnswersADontWithADelete(t *testing.T) {
	tree := buildCommandTree(rootCmd)
	for c, thing := range takeAwayThings(t) {
		for _, form := range []string{"shouldn't delete the %", "can't remove the %", "make sure nobody can delete a %", "avoid deleting the %",
			"create a user who can't delete a %", "stop people from deleting a %", "do not remove the %"} {
			q := strings.ReplaceAll(form, "%", thing)
			if a := runSearch(tree, strings.Fields(q), 1); len(a.Results) > 0 && deletes(a.Results[0].Command) {
				t.Errorf("%q finds %s first (%s)", q, a.Results[0].Command, c)
			}
		}
		for _, form := range []string{"add a % and delete the old one", "create a new %, then revoke the old one", "connect a % and remove the other"} {
			q := strings.ReplaceAll(form, "%", thing)
			if a := runSearch(tree, strings.Fields(q), 1); a.GoodMatch && takesAway(a.Results[0].Command) {
				t.Errorf("%q is sure of %s (%s)", q, a.Results[0].Command, c)
			}
		}
	}
}

// "Delete old clicks" is a task's own phrase, which is a sure answer however
// it scores; "can't delete old clicks" has the same meaningful words.
func TestSearchReadsADontBeforeATasksOwnPhrase(t *testing.T) {
	tree := buildCommandTree(rootCmd)
	if a := runSearch(tree, strings.Fields("delete old clicks"), 1); !a.named || !deletes(a.Results[0].Command) {
		t.Fatalf("no longer a task's own phrase: %+v", a)
	}
	if a := runSearch(tree, strings.Fields("can't delete old clicks"), 1); a.GoodMatch || len(a.Results) > 0 && deletes(a.Results[0].Command) {
		t.Errorf("sure %v, %+v", a.GoodMatch, a.Results)
	}
}

// Reading what a request rules out does not hide a delete it asks for.
func TestSearchStillAnswersADeleteThatIsAskedFor(t *testing.T) {
	tree := buildCommandTree(rootCmd)
	for _, c := range []struct {
		query, want string
		sure        bool
	}{
		{"delete an api key", "p202 user apikey delete", true},
		{"delete the attribution model", "p202 attribution model delete", true},
		{"turn on the kill switch", "p202 agent-guard kill", true},
		{"i added stripe twice, take one away", "p202 ltv integrations delete", false},
		{"this goal isn't needed, delete the goal", "p202 goal delete", false},
		{"the campaign doesn't work, delete the campaign", "p202 campaign delete", false},
	} {
		a := runSearch(tree, strings.Fields(c.query), 1)
		if len(a.Results) == 0 || a.Results[0].Command != c.want || c.sure && !a.GoodMatch {
			t.Errorf("%q: sure %v, %+v; want %s", c.query, a.GoodMatch, a.Results, c.want)
		}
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
	for query, want := range map[string]statedRequest{
		"add a campaign":                             {opens: actionMake},
		"please help me set up a rotator":            {opens: actionMake},
		"turn the filter back on":                    {opens: actionMake},
		"delete tracker 9":                           {opens: actionDelete, takes: true},
		"take the old app off the list":              {opens: actionDelete, takes: true},
		"turn it off":                                {opens: actionStop, takes: true},
		"pausing campaign 3":                         {opens: actionStop, takes: true},
		"don't delete the model, make it inactive":   {spares: true},
		"archive it without deleting it":             {opens: actionStop, takes: true, spares: true},
		"someone added this by mistake, get it gone": {takes: true},
		"no, throw that change away":                 {opens: actionDelete, takes: true},
		"no delete it":                               {opens: actionDelete, takes: true},
		"there is no need to delete it":              {spares: true},
		"no need to delete it":                       {spares: true},
		"clicks by country":                          {},
		// Every way of saying not to.
		"shouldn't delete the model":              {spares: true},
		"you shouldn\u2019t delete the model":     {spares: true},
		"shouldnt delete the model":               {spares: true},
		"it shouldn't ever be deleted":            {spares: true},
		"it cannot be deleted":                    {spares: true},
		"it won't ever be deleted":                {spares: true},
		"make sure nobody can delete a goal":      {spares: true},
		"no one can delete a goal":                {spares: true},
		"avoid deleting the goal":                 {spares: true},
		"keep people from deleting goals":         {spares: true},
		"create a user who can't delete anything": {opens: actionMake, spares: true},
		"shouldn't pause the campaign":            {},
		// "Can" alone is no negation, nor is one in the clause before.
		"can you delete the goal":                 {opens: actionDelete, takes: true},
		"the link doesn't work, delete it":        {opens: actionMake, takes: true},
		"it isn't needed. remove it":              {takes: true},
		"it is not needed, delete it":             {takes: true},
		"delete clicks from 192.0.2.17":           {opens: actionDelete, takes: true},
		"remove the filter from testing":          {opens: actionDelete, takes: true},
		"clear clicks from before version 1.9.81": {opens: actionDelete, takes: true},
		// Asking to make one thing and take another away.
		"add an api key and revoke the old one":          {opens: actionMake, takes: true, both: true},
		"add an api key, revoke the old one":             {opens: actionMake, takes: true, both: true},
		"create a goal to replace the one i will delete": {opens: actionMake, takes: true, both: true},
		"turn on tracking and delete the filter":         {opens: actionMake, takes: true, both: true},
		"turn on the kill switch":                        {opens: actionMake, takes: true},
		"i added stripe twice, take one away":            {opens: actionMake, takes: true},
		"add an api key and don't delete the old one":    {opens: actionMake, spares: true},
	} {
		if got := statedActions(requestWords(query)); got != want {
			t.Errorf("%q: %+v, want %+v", query, got, want)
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
		keepActionInCharge(r, statedActions(requestWords(c.query)))
		if r[0].command != c.want || len(r) != 3 {
			t.Errorf("%q: %v, want %s first", c.query, r, c.want)
		}
	}
	r := ranking("change apply", "change discard")
	if keepActionInCharge(r, statedActions(requestWords("no, throw away that change"))); r[0].command != "p202 change discard" {
		t.Errorf("a change to throw away is not applied: %v", r)
	}
	// A delete that leads by far stays: the words may say it another way.
	r = ranking("goal delete", "x list", "goal create")
	r[1].score, r[2].score = 5, 4
	keepActionInCharge(r, statedActions(requestWords("the goal has to go")))
	if r[0].command != "p202 goal delete" {
		t.Errorf("a clear lead: %v", r)
	}
	r = ranking("goal delete", "x list", "goal create")
	r[1].score, r[2].score = 5, 4
	keepActionInCharge(r, statedActions(requestWords("do not delete the goal")))
	if r[0].command != "p202 x list" {
		t.Errorf("a delete the words rule out, by however much it leads: %v", r)
	}
	r = ranking("goal create", "x list", "goal delete")
	keepActionInCharge(r, statedActions(requestWords("remove the goal")))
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
		if q == "" || statedActions(requestWords(q)).takes {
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
