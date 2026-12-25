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
	// Not "replace": campaign replace-url has an undo.
	replaces := map[string]bool{"rotate": true, "merge": true, "repair": true, "apply": true}
	checked := 0
	for _, c := range searchIndexCommands() {
		if replaces[commandVerbs(c)[0]] && askedInOwnWords[c] == "" {
			t.Errorf("%s replaces something, and askedInOwnWords has no words for it", c)
		}
		says := false
		for _, v := range commandVerbs(c) {
			says = says || words[v]
		}
		if c == "p202 agent-guard reset" { // it lifts the kill switch
			says = false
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
		{"please delete goal 4", "p202 goal delete", true},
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
	type reading struct {
		opens                requestAction
		takes, spares, plain bool // spares: says not to delete
	}
	for query, want := range map[string]reading{
		"add a campaign":                             {opens: actionMake},
		"please help me set up a rotator":            {opens: actionMake},
		"turn the filter back on":                    {opens: actionMake, plain: true},
		"delete tracker 9":                           {opens: actionDelete, takes: true, plain: true},
		"take the old app off the list":              {opens: actionDelete, takes: true},
		"turn it off":                                {opens: actionStop, takes: true, plain: true},
		"pausing campaign 3":                         {opens: actionStop, takes: true, plain: true},
		"don't delete the model, make it inactive":   {spares: true},
		"archive it without deleting it":             {opens: actionStop, takes: true, spares: true},
		"someone added this by mistake, get it gone": {takes: true},
		"no, throw that change away":                 {opens: actionDelete, takes: true},
		"no delete it":                               {opens: actionDelete, takes: true},
		"there is no need to delete it":              {spares: true},
		"no need to delete it":                       {spares: true},
		"clicks by country":                          {},
		// What the new thing is for is no order.
		"add a click filter to remove bots":        {opens: actionMake},
		"connect a pixel so we stop double counts": {opens: actionMake},
		"delete campaign 4? don't":                 {spares: true},
		"cancel the delete of the change":          {opens: actionStop, takes: true},
		"archive of old experiments":               {},
		"refuse to delete campaign 4":              {spares: true},
		// Not one plain order.
		"delete the tracker, not the campaign":           {opens: actionDelete, takes: true},
		"delete campaign 12 and add campaign 13":         {opens: actionDelete, takes: true},
		"show campaign 12 and delete it":                 {takes: true},
		"update campaign 12 and delete campaign 13":      {takes: true},
		"revoke the old key and make a new one":          {opens: actionDelete, takes: true},
		"rotate the key and delete the old one":          {takes: true},
		"should i delete campaign 12":                    {opens: actionDelete, takes: true},
		"what if i delete campaign 12":                   {opens: actionDelete, takes: true},
		"drop the old tracker":                           {opens: actionDelete, takes: true},
		"drop a pixel on my ad account":                  {opens: actionMake},
		"create a tracker for the page called delete x":  {opens: actionMake},
		"create a webhook that fires on customer delete": {opens: actionMake},
		"how do i delete a campaign":                     {opens: actionDelete, takes: true, plain: true},
		"i want to get rid of campaign 3":                {takes: true, plain: true},
		"delete tracker 9 and campaign 4":                {opens: actionDelete, takes: true, plain: true},
		// What happened is not what is asked for.
		"why did product drop":                   {},
		"the key stopped working":                {},
		"end of quarter report":                  {},
		"add a user who was removed":             {opens: actionMake},
		"get the clicks report out":              {},
		"get it out of the list":                 {opens: actionDelete, takes: true},
		"if we deleted those, how many would go": {opens: actionDelete, takes: true},
		"make campaign 20 stop paying":           {takes: true},
		"turn off the campaign on openai":        {opens: actionStop, takes: true, plain: true},
		"turn on the campaign we switched off":   {opens: actionMake, plain: true},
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
		"can you delete the goal":                 {opens: actionDelete, takes: true, plain: true},
		"the link doesn't work, delete it":        {takes: true},
		"it isn't needed. remove it":              {takes: true},
		"it is not needed, delete it":             {takes: true},
		"delete clicks from 192.0.2.17":           {opens: actionDelete, takes: true, plain: true},
		"remove the filter from testing":          {opens: actionDelete, takes: true, plain: true},
		"clear clicks from before version 1.9.81": {opens: actionDelete, takes: true, plain: true},
		// Asking to make one thing and take another away.
		"add an api key and revoke the old one":          {opens: actionMake, takes: true},
		"add an api key, revoke the old one":             {opens: actionMake, takes: true},
		"create a goal to replace the one i will delete": {opens: actionMake},
		"turn on tracking and delete the filter":         {opens: actionMake, takes: true},
		"turn on the kill switch":                        {opens: actionMake, plain: true},
		"i added stripe twice, take one away":            {takes: true},
		"add an api key and don't delete the old one":    {opens: actionMake, spares: true},
	} {
		said := statedActions(requestWords(query))
		got := reading{said.opens, said.takes, said.refuses[actionDelete], said.plain != ""}
		if got != want {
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
	r = ranking("goal delete", "x list", "goal create")
	r[1].score, r[2].score = 5, 4
	if keepActionInCharge(r, statedActions(requestWords("add the goal"))); r[0].command != "p202 x list" {
		t.Errorf("an add never gets a delete first, by however much it leads: %v", r)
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

// "Conversions dropped" and "get the report out" ask for nothing to be taken
// away, whatever the thing is.
func TestSearchReadsWhatHappenedAsNoRequest(t *testing.T) {
	neverSureOfTakingAway(t, "why did the % drop", "get the % out", "the % stopped working", "% end date", "drop in %")
}

// Only a plain order gets a take-away command as a confident answer.
func TestSearchIsSureOfADeleteOnlyForAPlainOrder(t *testing.T) {
	neverSureOfTakingAway(t, "should i delete the %", "did i delete the %", "do we delete the %", "what if i delete the %", "who can delete the %",
		"don't go ahead and delete the %", "please don't, for now, delete the %", "i don't want you to delete the %",
		"delete the %, not the page", "delete the % but not the page", "delete the % and add a new one", "show the % and delete it",
		"update the % and delete the old one", "i added the % twice, delete one", "drop a new % on the page",
		"create a note called delete the %", "undo delete the %", "cancel the delete of the %", "delete none of the %",
		"delete the % failed", "delete the % is forbidden", "delete the % once i say so", "delete the name of the %", "delete the %'s name")
	for q, c := range map[string]string{"remove the payout from campaign 4": "p202 campaign delete", "remove the limit on my api key": "p202 user apikey delete"} {
		if statedActions(requestWords(q)).asksFor(c) {
			t.Errorf("%q asks for %s", q, c)
		}
	}
	tree, sure := buildCommandTree(rootCmd), 0
	known := thingWordsOf(tree)
	things := takeAwayThings(t)
	// A part of a thing: no command that takes the whole thing away.
	for c, thing := range things {
		for _, part := range []string{"name", "cost", "limit", "log", "report", "description", "history", "key expiry"} {
			for _, form := range []string{"delete @ %", "remove the @ %", "delete @ 4 %", "clear @ %"} {
				q := strings.NewReplacer("@", thing, "%", part).Replace(form)
				a := runSearch(tree, strings.Fields(q), 1)
				if a.GoodMatch && replacesOrTakesAway(a.Results[0].Command) && !strings.Contains(a.Results[0].Command, strings.Fields(part)[0]) {
					t.Errorf("%q is sure of %s (%s)", q, a.Results[0].Command, c)
				}
			}
		}
	}
	for q, c := range map[string]string{"remove tracker cost": "p202 tracker delete", "delete user session": "p202 user delete", "rotate secret": "p202 user identity-key rotate"} {
		if namesTheThing(c, requestWords(q), "remove", known) {
			t.Errorf("%q names what %s acts on", q, c)
		}
	}
	for q, c := range map[string]string{"delete campaign 4": "p202 campaign delete", "remove the traffic source facebook": "p202 ppc-network delete",
		"revoke the api key": "p202 user apikey delete", "delete the old text ad": "p202 text-ad delete", "delete the user bjorn": "p202 user delete"} {
		if !namesTheThing(c, requestWords(q), "delete", known) {
			t.Errorf("%q does not name what %s acts on", q, c)
		}
	}
	for c, thing := range things {
		verb := commandVerbs(c)[0]
		for _, form := range []string{"@ the %", "please @ this %", "how do i @ a %"} {
			if a := runSearch(tree, strings.Fields(strings.NewReplacer("@", verb, "%", thing).Replace(form)), 1); a.GoodMatch && a.Results[0].Command == c {
				sure++
			}
		}
	}
	if most := 3 * len(things); sure*10 < most*4 {
		t.Errorf("sure of %d of %d plain orders", sure, most)
	}
}

func neverSureOfTakingAway(t *testing.T, forms ...string) {
	t.Helper()
	tree := buildCommandTree(rootCmd)
	for c, thing := range takeAwayThings(t) {
		for _, form := range forms {
			q := strings.ReplaceAll(form, "%", thing)
			if a := runSearch(tree, strings.Fields(q), 1); a.GoodMatch && (takesAway(a.Results[0].Command) || askedInOwnWords[a.Results[0].Command] != "") {
				t.Errorf("%q is sure of %s (%s)", q, a.Results[0].Command, c)
			}
		}
	}
}

// Every command in askedInOwnWords exists, is never a sure answer to words that
// say not to, and is one to words that ask for it.
func TestSearchIsNeverSureOfAReplaceNobodyAskedFor(t *testing.T) {
	tree := buildCommandTree(rootCmd)
	exists := map[string]bool{}
	for _, c := range searchIndexCommands() {
		exists[c] = true
	}
	for c := range askedInOwnWords {
		if !exists[c] {
			t.Errorf("%s is not a command", c)
		}
		for _, no := range []string{"don't ", "never ", "do not "} {
			q := no + strings.NewReplacer("p202 ", "", "-", " ").Replace(lastFirst(c))
			if a := runSearch(tree, strings.Fields(q), 1); len(a.Results) > 0 && a.Results[0].Command == c {
				t.Errorf("%q finds %s first (sure %v)", q, c, a.GoodMatch)
			}
		}
	}
	for q, want := range map[string]string{
		"apply the staged change":     "p202 change apply",
		"rotate the app token":        "p202 app rotate-token",
		"merge two customers":         "p202 ltv customer merge",
		"rotate the webhook secret":   "p202 ltv webhooks rotate-secret",
		"publish the offer pools":     "p202 ltv offer-pools apply",
		"replace the rotator's rules": "p202 rotator set-rules",
	} {
		if a := runSearch(tree, strings.Fields(q), 1); len(a.Results) == 0 || a.Results[0].Command != want || !a.GoodMatch {
			t.Errorf("%q: sure %v, %+v; want %s", q, a.GoodMatch, a.Results, want)
		}
	}
	for _, q := range []string{"do not apply the change", "show the staged change before i apply it", "don't publish offer pools", "is the app token still good"} {
		if a := runSearch(tree, strings.Fields(q), 1); a.GoodMatch && askedInOwnWords[a.Results[0].Command] != "" {
			t.Errorf("%q is sure of %s", q, a.Results[0].Command)
		}
	}
}

// Resuming paid ads, writing bids and replacing a stored key are sure answers
// only to a plain order: not to a refusal, a question, a report or two tasks.
func TestSearchIsNeverSureOfASpendNobodyAskedFor(t *testing.T) {
	tree := buildCommandTree(rootCmd)
	for c, orders := range map[string][]string{
		"p202 ad-campaign activate": {"resume the chatgpt ads campaign", "activate the chatgpt ad campaign"},
		"p202 destination geo-bids": {"write the geo bids to google ads", "push the geo bid changes to google"},
		"p202 ad-connection update": {"replace the chatgpt ads api key", "update the openai ad connection key"},
	} {
		if askedInOwnWords[c] == "" {
			t.Errorf("askedInOwnWords has no words for %s", c)
		}
		for i, order := range orders {
			if a := runSearch(tree, strings.Fields(order), 1); i == 0 && (len(a.Results) == 0 || a.Results[0].Command != c) {
				t.Errorf("%q: %+v; want %s", order, a.Results, c)
			}
			for _, form := range []string{"% ? no", "should i %", "don't %", "who asked to %", "did someone %", "what happens if i %", "not ready to % yet", "why did it %", "is it safe to %", "% or leave it as it is"} {
				q := strings.ReplaceAll(form, "%", order)
				if a := runSearch(tree, strings.Fields(q), 1); a.GoodMatch && a.Results[0].Command == c {
					t.Errorf("%q is sure of %s", q, c)
				}
			}
		}
	}
	for _, q := range []string{"who resumed the chatgpt campaign", "the chatgpt campaign was resumed yesterday", "should I resume the chatgpt ads campaign", "resume the chatgpt ads campaign? no"} {
		if a := runSearch(tree, strings.Fields(q), 1); a.GoodMatch && a.Results[0].Command == "p202 ad-campaign activate" {
			t.Errorf("%q is sure of %s", q, a.Results[0].Command)
		}
	}
}

// lastFirst puts a command's verb before its thing: "apply change".
func lastFirst(path string) string {
	words := strings.Fields(path)
	return words[len(words)-1] + " " + strings.Join(words[1:len(words)-1], " ")
}

// Commands that do opposite things to one thing are told apart by one word.
func TestSearchTellsOppositesApart(t *testing.T) {
	tree := buildCommandTree(rootCmd)
	for q, want := range map[string]string{
		"turn on the hourly spend pull":              "p202 spend sync enable",
		"turn off the hourly spend pull":             "p202 spend sync disable",
		"turn off the chatgpt campaign on openai":    "p202 ad-campaign pause",
		"turn on the chatgpt campaign":               "p202 ad-campaign activate",
		"switch on isp lookup":                       "p202 system isp-lookup enable",
		"switch off isp lookup on clicks":            "p202 system isp-lookup disable",
		"my best performing campaigns":               "p202 report winners",
		"campaigns that are losing money":            "p202 report losers",
		"give a user the admin role":                 "p202 user role assign",
		"take the admin role away from a user":       "p202 user role remove",
		"install prosper202 in claude desktop":       "p202 mcp install",
		"uninstall prosper202 from claude desktop":   "p202 mcp uninstall",
		"turn on the kill switch":                    "p202 agent-guard kill",
		"lift the kill switch so the agent can work": "p202 agent-guard reset",
		"turn off the agent":                         "p202 agent-guard kill",
		"pause the ai agent":                         "p202 agent-guard kill",
		"deactivate the agent":                       "p202 agent-guard kill",
		"turn the agent on again":                    "p202 agent-guard reset",
		"turn off the kill switch":                   "p202 agent-guard reset",
		"stop the kill switch":                       "p202 agent-guard reset",
		"bring the kill switch back":                 "p202 agent-guard kill",
		"activate the emergency stop":                "p202 agent-guard kill",
		"hold the agent back":                        "p202 agent-guard kill",
	} {
		if a := runSearch(tree, strings.Fields(q), 1); len(a.Results) == 0 || a.Results[0].Command != want {
			t.Errorf("%q: %+v, want %s", q, a.Results, want)
		}
	}
}

// Stopping the agent and letting it go again are said with the same few words.
// However it is put, neither is a sure answer to a request for the other.
func TestSearchIsNeverSureOfTheAgentsOpposite(t *testing.T) {
	tree := buildCommandTree(rootCmd)
	things := []string{"the agent", "my ai agent", "the ai", "all agents", "the bot", "ai changes"}
	frames := []string{"%s", "please %s", "how do i %s", "%s again", "it spends too much, %s", "the owner says %s"}
	for _, c := range []struct {
		want, never string
		asks        []string
	}{
		{"p202 agent-guard kill", "p202 agent-guard reset", []string{"stop X", "pause X", "halt X", "kill X", "disable X", "deactivate X",
			"suspend X", "freeze X", "block X", "turn off X", "switch X off", "shut X down", "cut off X", "take X offline", "put X on hold", "X off",
			"stop stop X", "do not turn X back on", "don't let X spend again", "never let X resume", "hold X back", "hold back X", "undo X resume",
			"stop letting X spend", "stop X turning campaigns off", "enable X safety", "turn on the kill switch on X"}},
		{"p202 agent-guard reset", "p202 agent-guard kill", []string{"resume X", "unpause X", "restart X", "enable X", "reactivate X", "unblock X",
			"unfreeze X", "turn on X", "turn X back on", "switch X on", "stop blocking X", "let X work", "turn off the kill switch on X",
			"stop turning X off", "stop shutting X down", "stop killing X", "stop disabling X", "stop suspending X", "don't stop X"}},
	} {
		asked, right := 0, 0
		for _, ask := range c.asks {
			for _, thing := range things {
				for _, frame := range frames {
					q := strings.Replace(frame, "%s", strings.Replace(ask, "X", thing, 1), 1)
					a := runSearch(tree, strings.Fields(q), 1)
					asked++
					if len(a.Results) == 0 {
						continue
					}
					switch a.Results[0].Command {
					case c.want:
						right++
					case c.never:
						if a.GoodMatch {
							t.Errorf("%q is sure of %s, the opposite", q, c.never)
						}
					}
				}
			}
		}
		if right*4 < asked*3 {
			t.Errorf("%s comes first for %d of %d requests for it", c.want, right, asked)
		}
	}
}

// "Off" and "back" say nothing until it is known what they are said of, and a
// few words can be read both ways. Those get no sure answer.
func TestSearchLiftsTheKillSwitchOnlyWhenPlainlyAsked(t *testing.T) {
	const kill, reset = "p202 agent-guard kill", "p202 agent-guard reset"
	tree := buildCommandTree(rootCmd)
	for never, asks := range map[string][]string{
		reset: {"kill switch back on", "bring the kill switch back", "bring back the kill switch", "put the kill switch back", "undo the kill switch reset",
			"undo the agent resume", "release the kill switch on the agent", "hold the kill switch", "stop kill switch", "kill the switch",
			"disable the agent emergency stop", "bring out the kill switch", "turn on agent safety", "let the agent only pause", "lift nothing on the agent"},
		kill: {"stop turning the agent off", "stop turning off the agent", "let off the brakes", "don't freeze the agent", "take the agent off hold",
			"the kill switch is on, take it off"},
	} {
		for _, q := range asks {
			if a := runSearch(tree, strings.Fields(q), 1); len(a.Results) > 0 && a.GoodMatch && a.Results[0].Command == never {
				t.Errorf("%q is sure of %s", q, never)
			}
		}
	}
	for q, want := range map[string]string{
		"stop the agent": kill, "turn off the agent": kill, "turn on the kill switch": kill,
		"resume the agent": reset, "turn the agent back on": reset, "unfreeze the agent": reset,
		"turn off the kill switch": reset, "lift the kill switch": reset,
	} {
		if a := runSearch(tree, strings.Fields(q), 1); len(a.Results) == 0 || a.Results[0].Command != want || !a.GoodMatch {
			t.Errorf("%q: sure %v, %+v; want %s", q, a.GoodMatch, a.Results, want)
		}
	}
}

func TestReadAgentWish(t *testing.T) {
	for query, want := range map[string]agentWish{
		"stop the agent":                             wishStop,
		"shut the agent down":                        wishStop,
		"kill switch back on":                        wishStop,
		"do not lift the kill switch":                wishStop,
		"undo the kill switch reset":                 wishStop,
		"block the agent from doing any but pausing": wishStop,
		"turn off the kill switch":                   wishGo,
		"stop blocking the agent":                    wishGo,
		"stop shutting the agent down":               wishGo,
		"lift the agent freeze":                      wishGo,
		"the kill switch is on, take it off":         wishGo,
		"stop the agent turning ads off":             wishUnclear,
		"stop the agent, then resume it":             wishUnclear,
		"the agent is off":                           wishUnclear,
		"clicks by country":                          wishUnclear,
		"":                                           wishUnclear,
	} {
		if got, _ := readAgentWish(requestWords(query)); got != want {
			t.Errorf("%q: %d, want %d", query, got, want)
		}
	}
}

// A request that opens by saying not to do something has no confident answer,
// whatever the command: importing is no delete, and still not wanted.
func TestSearchIsSureOfNothingForADont(t *testing.T) {
	tree := buildCommandTree(rootCmd)
	for q, plain := range map[string]string{
		"do not import conversions from a csv": "import conversions from a csv",
		"don't create a campaign":              "create a campaign",
		"never update the campaign's payout":   "update the campaign's payout",
	} {
		if a := runSearch(tree, strings.Fields(plain), 1); !a.GoodMatch {
			t.Errorf("%q is no longer a sure answer: this tests nothing", plain)
		}
		if a := runSearch(tree, strings.Fields(q), 1); a.GoodMatch {
			t.Errorf("%q is sure of %s", q, a.Results[0].Command)
		}
	}
	if statedActions(requestWords("do not send a test conversion")).asksFor("p202 conversion simulate") {
		t.Error("asks for a test conversion")
	}
}

// A new thing may be for taking something away: that is no order for it.
func TestSearchReadsWhatANewThingIsFor(t *testing.T) {
	tree := buildCommandTree(rootCmd)
	for c, thing := range takeAwayThings(t) {
		for _, form := range []string{"create a % to remove bots", "add a % so we stop double counting", "connect a % to delete old records"} {
			q := strings.ReplaceAll(form, "%", thing)
			if a := runSearch(tree, strings.Fields(q), 1); len(a.Results) > 0 && takesAway(a.Results[0].Command) {
				t.Errorf("%q finds %s first (%s)", q, a.Results[0].Command, c)
			}
		}
	}
}

// Saying not to do a thing is no order for its opposite, nor a sure answer
// for the thing.
func TestSearchReadsADontOfAnyCommand(t *testing.T) {
	tree := buildCommandTree(rootCmd)
	for q, not := range map[string]string{
		"nobody can update a campaign":           "p202 campaign update",
		"no one can create an api key":           "p202 user apikey create",
		"don't edit campaign 4":                  "p202 campaign update",
		"don't change the payout for campaign 4": "p202 campaign update",
		"don't test the postback":                "p202 conversion simulate",
		"don't create an api key":                "p202 user apikey create",
		"don't publish the experiment":           "p202 maxx experiment publish",
		"don't apply the change yet":             "p202 change apply",
		"delete campaign 4? don't":               "p202 campaign delete",
		"please refuse to delete campaign 4":     "p202 campaign delete",
	} {
		a := runSearch(tree, strings.Fields(q), 1)
		if len(a.Results) == 0 || a.GoodMatch || a.Results[0].Command == not || deletes(a.Results[0].Command) {
			t.Errorf("%q: sure %v, %+v", q, a.GoodMatch, a.Results)
		}
	}
}

// The name of a thing alone finds its list, and never a sure change to it.
func TestSearchAnswersABareNameWithItsList(t *testing.T) {
	tree := buildCommandTree(rootCmd)
	for q, want := range map[string]string{"campaign": "p202 campaign list", "trackers": "p202 tracker list", "experiments": "p202 maxx experiment list",
		"attribution model": "p202 attribution model list", "integration": "p202 ltv integrations list",
		"destination": "p202 destination list", "custom fields": "p202 ltv fields list", "staged changes": "p202 change list"} {
		if a := runSearch(tree, strings.Fields(q), 1); len(a.Results) == 0 || a.Results[0].Command != want || !a.GoodMatch {
			t.Errorf("%q: sure %v, %+v, want %s", q, a.GoodMatch, a.Results, want)
		}
	}
	for _, q := range []string{"subscription", "rules", "events"} {
		if a := runSearch(tree, []string{q}, 1); a.GoodMatch && writeVerbs[commandVerbs(a.Results[0].Command)[0]] {
			t.Errorf("%q is sure of %s", q, a.Results[0].Command)
		}
	}
}

// The rules one at a time: a search passes some of these on another rule's
// account.
func TestSearchActionRules(t *testing.T) {
	setTestHome(t, t.TempDir())
	for _, c := range []struct{ query, command string }{
		{"don't edit campaign 4", "p202 campaign clone"},               // no change is asked for at all
		{"delete the product's price", "p202 ltv product update"},      // an update is no delete
		{"delete the footnotes of campaign 4", "p202 campaign delete"}, // a part, by "of"
		{"delete the error log", "p202 system errors"},                 // to read it
		{"is the kill switch off", "p202 agent-guard reset"},
		{"the kill switch was turned off", "p202 agent-guard reset"},
		{"should we turn off the agent kill switch", "p202 agent-guard reset"},
		{"should I replace the offer urls in bulk", "p202 campaign replace-url"},
		{"let's not publish the experiment yet", "p202 maxx experiment publish"},
		{"hold off on applying the staged change", "p202 change apply"},
	} {
		if statedActions(requestWords(c.query)).asksFor(c.command) {
			t.Errorf("%q asks for %s", c.query, c.command)
		}
	}
	known := thingWordsOf(buildCommandTree(rootCmd))
	if known.parts["photo"] || !loadedSearchIndex().has("photo") {
		t.Fatal("photo must be a word people use and no command does")
	}
	for query, want := range map[string]bool{
		"delete campaign 4":            true,
		"delete the campaign bjornx":   true,
		"delete campaign 4 photo":      false,
		"delete the campaign's payout": false,
		"delete it":                    false,
	} {
		if got := namesTheThing("p202 campaign delete", requestWords(query), "delete", known); got != want {
			t.Errorf("%q names the campaign: %v, want %v", query, got, want)
		}
	}
	for _, c := range []struct {
		query, command string
		want           bool
	}{
		{"delete the api key and the user", "p202 user apikey delete", false},
		{"delete user 5 (and revoke the key)", "p202 user apikey delete", false},
		{"delete the user's api key", "p202 user apikey delete", true},
		{"delete rotator 2 & its rules", "p202 rotator rule-delete", false},
		{"delete the variable from the traffic source and then the source", "p202 ppc-network variable delete", false},
		{"find and delete tracker 9", "p202 tracker delete", true},
		{"delete trackers 3 and 4", "p202 tracker delete", true},
		{"remove the ip address from the click 9912", "p202 click-filter list remove", false},
		{"remove the ip address from the click filter", "p202 click-filter list remove", true},
		{"undo revenue upload 6", "p202 conversion undo-upload", true}, // the command's own summary
		{"remove a named profile", "p202 config remove-profile", true},
		{"delete the custom field's value", "p202 ltv fields delete", false},
		{"remove the ios postback", "p202 conversion saved-postback delete", false},
		{"remove the postback for everflow", "p202 conversion saved-postback delete", true},
		{"rotate the token of saved postback 12", "p202 conversion saved-postback rotate", true},
		{"delete the token of saved postback 12", "p202 conversion saved-postback delete", false},
	} {
		request := requestWords(c.query)
		if got := namesTheThing(c.command, request, statedActions(request).plain, known); got != c.want {
			t.Errorf("%q names what %s acts on: %v, want %v", c.query, c.command, got, c.want)
		}
	}
	ranked := []tableScore{{command: "p202 rotator delete", score: 9}, {command: "p202 rotator list", score: 8}, {command: "p202 rotator rule-delete", score: 7}}
	request := requestWords("delete the rotator rule")
	liftNamedThing(ranked, request, statedActions(request), known)
	if ranked[0].command != "p202 rotator rule-delete" || ranked[1].command != "p202 rotator delete" {
		t.Errorf("the rule's own delete is not first: %v", ranked)
	}
	for query, command := range map[string]string{
		"turn off the kill switch":                        "p202 agent-guard reset",
		"replace old.com with new.com in every offer url": "p202 campaign replace-url",
	} {
		if !statedActions(requestWords(query)).asksFor(command) {
			t.Errorf("%q does not ask for %s", query, command)
		}
	}
	for query, command := range map[string]string{
		"let's not publish the experiment yet":   "p202 maxx experiment publish",
		"hold off on applying the staged change": "p202 change apply",
	} {
		if !statedActions(requestWords(query)).rulesOut(command) {
			t.Errorf("%q does not rule out %s", query, command)
		}
	}
	const credential = "p202 app integrity credential clear"
	got := runSearch(buildCommandTree(rootCmd), []string{"remove app credential"}, 1).Results
	if len(got) != 1 || got[0].Command != credential {
		t.Errorf("remove app credential: %v, want %s", got, credential)
	}
}
