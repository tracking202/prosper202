package cmd

import (
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/spf13/cobra"
)

var commandsByPath = sync.OnceValue(func() map[string]*commandInfo {
	tree, out := buildCommandTree(rootCmd), map[string]*commandInfo{}
	for i := range tree.Commands {
		out[tree.Commands[i].Path] = &tree.Commands[i]
	}
	return out
})

func ordered(t *testing.T, query, path string) bool {
	t.Helper()
	c := commandsByPath()[path]
	if c == nil {
		t.Fatalf("%s is not a command", path)
	}
	return ordersIt(query, c)
}

// A command that takes something away or replaces it is no confident answer to
// anything until orderForms says how it is asked for.
func TestEveryCommandThatNeedsAnOrderHasItsForms(t *testing.T) {
	commands := commandsByPath()
	for path := range commands {
		if short := strings.TrimPrefix(path, "p202 "); searchable(commands[path]) && needsAnOrder(path) != (len(orderForms[short]) > 0) {
			t.Errorf("%s needs an order: %v; orderForms has %d ways to give it", path, needsAnOrder(path), len(orderForms[short]))
		}
	}
	for short := range orderForms {
		if commands["p202 "+short] == nil {
			t.Errorf("orderForms: %q is not a command", short)
		}
	}
}

// eachOrder calls f with an order for each verb and thing of each command.
func eachOrder(t *testing.T, f func(c *commandInfo, verb, thing string)) {
	t.Helper()
	commands, n := commandsByPath(), 0
	for short, forms := range orderForms {
		for _, form := range forms {
			for _, verb := range strings.Split(form.verbs, "|") {
				for _, thing := range strings.Split(form.things, "|") {
					n++
					thing = strings.NewReplacer("#", "4", "+", "s", "!", "", "than @", "than 90 days", "@", "90 days ago").Replace(thing)
					if strings.HasSuffix(thing, " from") {
						thing += " " + map[bool]string{true: "claude", false: "192.0.2.17"}[short == "mcp uninstall"]
					}
					f(commands["p202 "+short], verb, thing)
				}
			}
		}
	}
	if n < 1500 {
		t.Fatalf("%d orders: the forms are no longer read", n)
	}
}

// A command that takes no id acts on all there is of its thing, so "publish
// offer pool 3" does not ask for it.
func TestACommandThatTakesNoIDIsNoOrderForOne(t *testing.T) {
	names := map[string]bool{"campaign replace-url": true} // it takes two texts, as flags
	n := 0
	var walk func(c *cobra.Command)
	walk = func(c *cobra.Command) {
		path := strings.TrimPrefix(c.CommandPath(), "p202 ")
		if _, ok := orderForms[path]; ok && !strings.ContainsAny(c.Use, "<[") {
			if n++; !actsOnAll[path] && !names[path] {
				t.Errorf("%s takes no id and is not in actsOnAll", path)
			}
		}
		for _, sub := range c.Commands() {
			walk(sub)
		}
	}
	walk(rootCmd)
	if n < 10 {
		t.Fatalf("%d commands with no id: the tree is no longer read", n)
	}
}

func TestAnOrderIsReadHoweverItIsFramed(t *testing.T) {
	eachOrder(t, func(c *commandInfo, verb, thing string) {
		// "This agent" is not all of them, "my clicks" are not every account's,
		// and "my company" may be one's own account.
		short := strings.TrimPrefix(c.Path, "p202 ")
		one, mine := !actsOnAll[short], !onTheInstall[short] && short != "ltv company delete"
		for form, want := range map[string]bool{"V T": true, "please V the T": true, "Hey, V T now": true, "how do i V the T?": true,
			"how do i V a T": one, "i want to V this T, thanks": one, "V that T now": one, "can you V my T?": mine, "wants to V the T": false} {
			if q := strings.NewReplacer("V", verb, "T", thing).Replace(form); ordersIt(q, c) != want {
				t.Errorf("%q is an order for %s: %v", q, c.Path, !want)
			}
		}
		if v := strings.Fields(verb); len(v) > 1 && particles[v[1]] {
			if q := v[0] + " the " + thing + " " + strings.Join(v[1:], " "); !ordersIt(q, c) {
				t.Errorf("%q is no order for %s", q, c.Path)
			}
		}
	})
}

// One word too many, whatever it is, and there is no order.
func TestAnOrderHasNoWordThatIsNotUnderstood(t *testing.T) {
	spoiled := []string{"V all but the T", "V everything except the T", "V everything but the T", "V every T but one", "V all T", "V the losing T", "V the other T",
		"V the T name", "V the name of the T", "V the T report", "V the T's cost", "V half of the T", "V nothing on the T",
		"V the T on monday", "V the T tomorrow", "V the T every week", "V the T at 5pm", "V the T in hubspot", "V the T unless it sells", "V the T if it fails",
		"V the T once i say so", "V the T is wrong", "V the T was a mistake", "V the T failed", "V the T and add a new one", "V the T, not the page",
		"V the T instead of pausing it", "V the T? no", "V the T? don't", "V the T?", "can i V the T", "can i V the T?", "should i V the T", "did someone V the T", "who can V the T",
		"do we V the T", "is it safe to V the T", "don't V the T", "never V the T", "stop, V the T", "undo V the T", "stop V the T", "cancel V the T", "the owner says V the T",
		"V the T called blue but not red", "V the T named", "V the T called one two three four five six", "V", "the T", "V it"}
	// These act on every one there is.
	onAll := map[string]bool{"p202 conversion reset-subids": true, "p202 rotator set-rules": true, "p202 agent-guard kill": true, "p202 agent-guard reset": true,
		"p202 system retention delete-before": true}
	eachOrder(t, func(c *commandInfo, verb, thing string) {
		for _, form := range spoiled {
			if form == "V all T" && onAll[c.Path] {
				continue
			}
			q := strings.NewReplacer("V", verb, "T", thing).Replace(form)
			if ordersIt(q, c) {
				t.Errorf("%q is an order for %s", q, c.Path)
			}
		}
	})
}

// Words that order one command order no other.
func TestAnOrderIsForOneCommand(t *testing.T) {
	commands := commandsByPath()
	// Which clicks go is said by an id for the one, by a day for the other.
	both := map[string]bool{"p202 click delete": true, "p202 system retention delete-before": true}
	eachOrder(t, func(c *commandInfo, verb, thing string) {
		q := verb + " the " + thing
		for short := range orderForms {
			other := commands["p202 "+short]
			if other.Path != c.Path && ordersIt(q, other) && (!both[c.Path] || !both[other.Path]) {
				t.Errorf("%q orders both %s and %s", q, c.Path, other.Path)
			}
		}
	})
}

func TestOrdersIt(t *testing.T) {
	setSearchClock(t, 2026, 6, 10)
	for _, c := range []struct {
		query, command string
		want           bool
	}{
		{"delete campaign 4", "campaign delete", true},
		{"delete campaigns 4,5", "campaign delete", true},
		{"delete campaigns 4, 500", "campaign delete", true},
		{"delete campaigns 4,5000", "campaign delete", true},
		{"delete campaigns 4,50", "campaign delete", true},
		{"delete campaign 4,please", "campaign delete", true},
		{"delete campaign 4,500", "campaign delete", false},
		{"delete the landing-page", "landing-page delete", true},
		{"delete the landing_page", "landing-page delete", true},
		{"delete the -landing page", "landing-page delete", false},
		{"delete the landing- page", "landing-page delete", false},
		{"delete the landing page 4-", "landing-page delete", false},
		{"delete the users' api keys", "user apikey delete", true},
		{"delete user 5's api key", "user apikey delete", true},
		{"delete user 5's api keys", "user apikey delete", false},
		{"delete api keys from user 5", "user apikey delete", false},
		{"delete encodings of app 3", "app encoding delete", false},
		{"delete encoding 7", "app encoding delete", true},
		{"'delete campaign 5", "campaign delete", false},
		{"delete campaign '5", "campaign delete", false},
		{"delete campaign 5'4", "campaign delete", false},
		{"delete campaign. thanks", "campaign delete", true},
		{"delete campaign 5. thanks", "campaign delete", true},
		{"delete campaign 5 . thanks", "campaign delete", false},
		{"delete campaign #5", "campaign delete", true},
		{"delete campaign 4#5", "campaign delete", false},
		{"delete the campaign called don't", "campaign delete", false},
		{"discard the pending change i made by mistake", "change discard", false},
		{"banana the agent off", "agent-guard kill", false},
		{"delete an old click", "click delete", true},
		{"delete an old visit", "click delete", true},
		{"delete the old clicks", "click delete", false},
		{"merge the two customers 4 and 9", "ltv customer merge", true},
		{"delete our company", "ltv company delete", false},
		{"delete the click data older than 90 days 5", "system retention delete-before", false},
		{"remove prosper202 from", "mcp uninstall", false},
		{"delete campaigns 4, 5 and 6", "campaign delete", true},
		{"delete campaign id 4", "campaign delete", true},
		{"delete campaign 4 and", "campaign delete", false},
		{"delete campaign 4 and the user", "campaign delete", false},
		{"delete the campaign called Summer", "campaign delete", true},
		{"delete the campaign called \"Summer Sale\"", "campaign delete", true},
		{"delete the campaign called \"Summer Sale\" please", "campaign delete", true},
		{"delete the campaign called 'Summer Sale'", "campaign delete", true},
		{"delete the campaign called \u201cSummer Sale\u201d", "campaign delete", true},
		{"delete the campaign called \"50% off, today only!\"", "campaign delete", true},
		{"delete the campaigns called spring, summer and \"early autumn\"", "campaign delete", false},
		{"delete the campaigns called \"spring\" and \"summer\"", "campaign delete", true},
		{"delete the campaigns called spring", "campaign delete", false},
		{"delete the campaign called summer-sale", "campaign delete", true},
		{"delete the campaign called summer thanks", "campaign delete", true},
		{"delete the campaign called Summer Sale", "campaign delete", false}, // or "called summer tonight"
		{"delete the campaign called \"Summer Sale\" next week", "campaign delete", false},
		{"delete the campaign called \"Summer Sale", "campaign delete", false},
		{"delete the campaign called summer 4", "campaign delete", false},
		{"delete the campaign called mom's shop", "campaign delete", false},
		{"delete the named profile", "config remove-profile", true},
		{"delete the goal called signup from campaign 3", "goal campaign remove", true},
		{"delete the campaign called summer until friday", "campaign delete", false},
		{"delete the campaign named blue", "campaign delete", true},
		{"delete the campaign called blue, red", "campaign delete", false},
		{"delete the campaign called blue for red", "campaign delete", false},
		{"delete the campaign called blue but red", "campaign delete", false},
		{"delete the campaign called blue not red", "campaign delete", false},
		{"stop the agent called bob", "agent-guard kill", false},
		{"get rid of the old test campaign please", "campaign delete", true},
		{"delete the campaigns", "campaign delete", true},
		{"delete the campaign's payout", "campaign delete", false},
		{"delete my account", "ppc-account delete", false},
		{"delete the server", "config remove-profile", false},
		{"delete the chatgpt ad 9", "ad-connection delete", false},
		{"delete the refused postbacks", "conversion saved-postback delete", false},
		{"remove the ios postback", "conversion saved-postback delete", false},
		{"rotate the token of saved postback 12", "conversion saved-postback rotate", true},
		{"replace saved postback 2's signing secret", "conversion saved-postback rotate", true},
		{"replace saved postback 2's secret", "conversion saved-postback rotate", false}, // which of its two
		{"delete the token of saved postback 12", "conversion saved-postback delete", false},
		{"rotate the stripe api key", "user apikey rotate", false},
		{"delete the user's api key", "user apikey delete", true},
		{"revoke the api key of user 5", "user apikey delete", true},
		{"delete the text ad in google ads", "text-ad delete", false},
		{"remove goal 3 from campaign 5", "goal campaign remove", true},
		{"remove goal 3 from my campaign", "goal campaign remove", true},
		{"merge company 4 into company 9", "ltv company merge", true},
		{"remove 10.2.3.4 from the click filter list", "click-filter list remove", true},
		{"remove from the click filter list", "click-filter list remove", false},
		{"replace old.com with new.com in every offer url", "campaign replace-url", true},
		{"replace the offer url of campaign 3", "campaign replace-url", false},
		{"clear every conversion of campaign 6", "conversion reset-subids", true},
		{"delete clicks before may 2026", "system retention delete-before", true},
		{"delete all clicks before may 2026", "system retention delete-before", true},
		{"delete click data older than 90 days", "system retention delete-before", true},
		{"delete click data older than a year", "system retention delete-before", true},
		{"delete the click data from before march 5, 2026", "system retention delete-before", true},
		{"delete all clicks before 2026-03-05", "system retention delete-before", true},
		{"delete the click data before the start of this month", "system retention delete-before", true},
		{"delete the click data", "system retention delete-before", false},
		{"delete the click data before", "system retention delete-before", false},
		{"delete the click data 2025 before march", "system retention delete-before", false},
		{"delete the click data from 2025 before march", "system retention delete-before", false},
		{"delete the click data before friday", "system retention delete-before", false}, // or by then
		{"delete the click data before the end of the month", "system retention delete-before", false},
		{"delete the click data before next month", "system retention delete-before", false},
		{"delete the click data before march for campaign 3", "system retention delete-before", false},
		{"delete all click data", "system retention delete-before", false},
		{"delete clicks from 192.0.2.17", "click delete", true},
		// One of them is not all of them.
		{"delete the old clicks", "system retention delete-before", true},
		{"delete an old click", "system retention delete-before", false},
		{"delete old click 77", "system retention delete-before", false},
		{"delete click 77 before june", "system retention delete-before", false},
		{"delete click data 77", "system retention delete-before", false},
		{"delete my test click data", "system retention delete-before", false},
		{"delete click 77's data", "system retention delete-before", false},
		{"reset the subids of campaign 5", "conversion reset-subids", true},
		{"reset subid 123", "conversion reset-subids", false},
		{"clear conversion 88 of campaign 5", "conversion reset-subids", false},
		{"clear conversions 88 and 89 of campaign 5", "conversion reset-subids", false},
		{"clear the old conversions of campaign 5", "conversion reset-subids", false},
		{"reset the sub ids of campaign 5", "conversion reset-subids", true},
		{"replace the rules of rotator 3", "rotator set-rules", true},
		{"replace rotator 3's rules", "rotator set-rules", true},
		{"replace rotator 3 rules", "rotator set-rules", false},
		{"replace the rotator rules 3 and 4", "rotator set-rules", false},
		{"replace rule 4 of rotator 3", "rotator set-rules", false},
		{"change the rotator's rules", "rotator set-rules", false},
		{"replace a section of experiment 6", "maxx experiment set-sections", false},
		{"replace the sections of experiment 6", "maxx experiment set-sections", true},
		{"stop ai agent 5", "agent-guard kill", false},
		{"stop the old agent", "agent-guard kill", false},
		{"stop the agent changes", "agent-guard kill", true},
		{"stop agent change 4", "agent-guard kill", false},
		{"unblock the ai agent change", "agent-guard reset", false},
		// Whose it is may be another thing's.
		{"delete duplicate customers", "ltv customer erase", false},
		{"delete the old customer", "ltv customer erase", true},
		{"delete a duplicate conversion", "conversion delete", true},
		{"delete the duplicate company", "ltv company delete", false},
		{"delete the customer's company", "ltv company delete", false},
		{"delete customer 12's custom field", "ltv fields delete", false},
		{"delete campaign 5's category", "aff-network delete", false},
		{"delete conversion 88's destination", "destination delete", false},
		{"rotate app 5's token", "app rotate-token", true},
		{"delete the user called bob's role", "user delete", false},
		{"delete the campaign called \"summer\" clicks", "campaign delete", false},
		{"delete the campaign called \"summer\"", "campaign delete", true},
		{"delete the campaign with id 12", "campaign delete", true},
		{"delete the campaign with 12", "campaign delete", false},
		{"rotate the google ads key", "app integrity credential set", false},
		{"rotate the play integrity service account", "app integrity credential set", true},
		{"would you delete campaign 5?", "campaign delete", false},
		{"would you please delete campaign 5?", "campaign delete", true},
		{"what's the command to delete a campaign?", "campaign delete", true},
		{"delete the campaign for good", "campaign delete", false}, // some are kept, archived
		{"stop experiment 6 for good", "maxx experiment pause", false},
		{"delete the campaign i made by mistake", "campaign delete", true},
		{"delete campaign 5 by mistake", "campaign delete", false},
		{"delete campaign 5!", "campaign delete", true},
		{"!delete campaign 5", "campaign delete", false},
		{"delete campaign 5？", "campaign delete", false},
		{"delete campaigns != 5", "campaign delete", false},
		{"delete campaigns > 5", "campaign delete", false},
		{"~~delete campaign 5~~", "campaign delete", false},
		{"// delete campaign 5", "campaign delete", false},
		{"take prosper202 out of claude desktop", "mcp uninstall", false},
		{"uninstall prosper202 from claude desktop", "mcp uninstall", true},
		{"turn the kill switch on", "agent-guard kill", true},
		{"activate the emergency stop", "agent-guard kill", true},
		{"release the emergency stop", "agent-guard reset", true},
		{"activate the emergency stop", "agent-guard reset", false},
		{"turn the kill switch", "agent-guard kill", false},
		{"turn the kill switch off", "agent-guard kill", false},
		{"turn the kill switch off off", "agent-guard reset", false},
		{"let the agent work again", "agent-guard reset", false},
		{"let the agent only pause", "agent-guard reset", false},
		{"turn off the agent guard", "agent-guard kill", false},
		{"stop bots", "agent-guard kill", false},
		{"allow the bots", "agent-guard reset", false},
		{"resumed the agent", "agent-guard reset", false},
		{"can the agent resume?", "agent-guard reset", false},
		{"rotator rules", "rotator set-rules", false},
		{"traffic source shared by two users", "system traffic-source-owners split", false},
		// An id is one word, however it is written; two run together are not.
		{"delete app com.example.shop", "app delete", true},
		{"delete the custom field shoe_size", "ltv fields delete", true},
		{"delete campaign 9.don't", "campaign delete", false},
		{"delete campaign 9.until", "campaign delete", false},
		{"delete campaign 9.if", "campaign delete", false},
		{"delete campaign 9.but", "campaign delete", false},
		{"delete campaign 9.never", "campaign delete", false},
		{"get the campaign rid of", "campaign delete", false},
		{"delete the campaign banana id 4", "campaign delete", false},
		{"delete the campaign with", "campaign delete", false},
		{"delete campaigns 4, 5, and 6", "campaign delete", true},
		{"delete campaigns 4 5", "campaign delete", true},
		{"rewrite offer urls", "campaign replace-url", true},
		{"delete campaign hero-test", "campaign delete", false},
		{"how do i delete a campaign?", "campaign delete", true},
		{"how do i delete a campaign? never mind", "campaign delete", false},
		{"how do i? delete a campaign?", "campaign delete", false},
	} {
		if got := ordered(t, c.query, "p202 "+c.command); got != c.want {
			t.Errorf("%q is an order for %s: %v, want %v", c.query, c.command, got, c.want)
		}
	}
}

// sureOf is the command search is sure of for a request, "" for none.
func sureOf(tree commandTree, query string) string {
	if a := runSearch(tree, []string{query}, 1); a.GoodMatch {
		return strings.TrimPrefix(a.Results[0].Command, "p202 ")
	}
	return ""
}

// "Delete the click data before a day" keeps the day and all after it, so it
// is no answer to a delete of one period, which is the part it would keep.
func TestSearchTellsAPeriodFromAllBeforeIt(t *testing.T) {
	setSearchClock(t, 2026, 6, 10)
	tree := buildCommandTree(rootCmd)
	for _, period := range []string{"from today", "from yesterday", "from last week", "of last month", "for march", "from march", "from 2025", "since march", "after march", "since yesterday",
		"in the last 30 days", "from the last 7 days", "from this month", "between march and may", "from march to may", "from the week before", "from 30 days ago", "newer than 30 days", "not older than 30 days", "on march 5", "today"} {
		for _, form := range []string{"delete the click data %", "wipe my click data %", "please remove all click data %", "delete old click data %", "delete all clicks %"} {
			if q := strings.ReplaceAll(form, "%", period); sureOf(tree, q) == "system retention delete-before" {
				t.Errorf("%q is sure of a delete of all before it", q)
			}
		}
	}
	for _, day := range []string{"before march", "from before march 5", "older than 60 days", "older than a year", "from before last month", "before 2026-03-05", "from before yesterday"} {
		for _, form := range []string{"delete the click data %", "please delete all clicks %", "how do i purge old click data %"} {
			if q := strings.ReplaceAll(form, "%", day); sureOf(tree, q) != "system retention delete-before" {
				t.Errorf("%q is sure of %q", q, sureOf(tree, q))
			}
		}
	}
}

// What follows a name is part of the request: a time, an exception, a
// condition or another thing.
func TestSearchKnowsWhereANameEnds(t *testing.T) {
	tree := buildCommandTree(rootCmd)
	orders := map[string]string{"delete the campaign": "campaign delete", "resume the chatgpt campaign": "ad-campaign activate", "publish the experiment": "maxx experiment publish",
		"erase the customer": "ltv customer erase", "delete the user": "user delete", "pause the chatgpt ad": "ad-campaign pause", "archive the experiment": "maxx experiment archive"}
	for order, command := range orders {
		for _, name := range []string{"called summer", "named summer", "called \"summer sale\"", "called \"black friday\" please", "called summer now"} {
			if q := order + " " + name; sureOf(tree, q) != command {
				t.Errorf("%q is sure of %q, want %s", q, sureOf(tree, q), command)
			}
		}
		for _, more := range []string{"called summer tonight", "called summer next week", "called summer this evening", "called summer friday", "called summer in march", "called summer in two weeks", "called summer whenever it stops selling",
			"called summer pending approval", "called summer assuming it lost money", "called summer provided it is unused", "called anything besides summer", "named anything other than summer", "called whatever but summer",
			"called summer apart from the clicks", "called summer excluding march", "called summer clicks", "called summer or winter", "called \"summer\" next month", "called \"summer sale\" unless it sells", "called summer rather than winter", "called"} {
			if q := order + " " + more; sureOf(tree, q) != "" {
				t.Errorf("%q is sure of %s", q, sureOf(tree, q))
			}
		}
	}
}

// To start "an" experiment is to make one. Publish puts one that is there
// live.
func TestSearchStartsANewExperimentWithoutPublishingOne(t *testing.T) {
	tree := buildCommandTree(rootCmd)
	for _, q := range []string{"start an experiment", "launch an experiment", "start a maxx test", "how do i start a maxx experiment", "please launch a maxx experiment", "let's start an experiment now", "start experiments", "launch a new experiment", "start another experiment"} {
		if sureOf(tree, q) == "maxx experiment publish" {
			t.Errorf("%q is sure of publish", q)
		}
	}
	// First is what holds after a rebuild; how sure it is may move.
	if q := "start an experiment"; runSearch(tree, strings.Fields(q), 1).Results[0].Command != "p202 maxx experiment create" {
		t.Errorf("%q does not find create first", q)
	}
	for _, q := range []string{"start the experiment", "start experiment 6", "launch my maxx experiment", "publish an experiment", "how do i publish the maxx test", "start the experiment called hero"} {
		if sureOf(tree, q) != "maxx experiment publish" {
			t.Errorf("%q is sure of %q", q, sureOf(tree, q))
		}
	}
}

// What a search is asked in full: none of these gets a take-away command, a
// replace or the kill switch as a sure answer.
func TestSearchIsNeverSureOfWhatItOnlyHalfUnderstands(t *testing.T) {
	neverSureOfTakingAway(t, "delete all but the %", "delete everything except the %", "revoke everything but the %", "delete all %", "delete the %?",
		"can i delete the %", "can we remove the %?", "delete the % every monday", "delete the % on friday", "delete the % is wrong", "deleting the % was a mistake",
		"delete the % in hubspot", "stop deleting the %", "undo deleting the %", "stop disabling the %", "turn off the % pause", "stop pausing the %",
		"delete the losing %", "the % got deleted", "who deleted the %")
	tree := buildCommandTree(rootCmd)
	for _, q := range []string{"stop bots", "block ai bots", "allow the bots", "turn off the agent guard", "pause the agent guard", "can the agent resume?",
		"resumed the agent", "released the kill switch", "stop everything but the ai agent", "stop the ai agent on weekends", "stop half of the ai agent",
		"does the agent resume", "do we resume the agent", "resume the agent's report", "resume the agent so it can work", "turn the kill switch back off",
		"take the kill switch down", "take it off the kill switch", "turn off the switch", "stop pause the agent", "stop disabling isp lookup",
		"stop retrying failed attribution", "delete the chatgpt ad 9", "delete the postback for conversion 5", "rotate the stripe api key", "is the profile untagged",
		"who rotated the api key", "cancel the chatgpt ad",
		"reverse the shopify refund", "roll back the refund", "rotate the google ads key"} {
		a := runSearch(tree, strings.Fields(q), 1)
		if a.GoodMatch && (needsAnOrder(a.Results[0].Command) || writes(a.Results[0].Command)) {
			t.Errorf("%q is sure of %s", q, a.Results[0].Command)
		}
	}
}

// Each of these was once a sure answer for more, less or other than it asks.
func TestSearchIsNotSureOfARequestThatOnlyLooksLikeAnOrder(t *testing.T) {
	tree := buildCommandTree(rootCmd)
	for _, q := range []string{
		// A sign, a time or a part of a thing is no id.
		"delete campaigns 4, no 5", "remove users 3, 4, no 5", "delete campaign 4... no 5", "delete rotator 3/rules/4", "delete user 5/apikeys/9", "delete customer 7/aliases/2",
		"delete app 5/token", "delete campaign 4/clicks", "delete campaign 4:payout", "delete customers under-18", "delete campaigns non-5", "delete campaigns pre-2024", "delete campaigns top-10",
		"delete campaign sans-4", "delete conversions last-7-days", "delete campaign 4.nevermind", "delete campaign 9.wait", "delete campaign 9.monday", "delete conversions 100-200",
		"pause chatgpt ad 9 @ 17:30", "delete tracker 9 5:30pm", "pause chatgpt ads 12/24-12/26", "turn off chatgpt ads 22:00-06:00", "pause experiment 7-days", "delete campaign 9 2027-01-01",
		"delete campaign offer-url-2", "remove campaign aff_campaign_url_2", "delete user api-key-2", "delete goal 4 campaign_id 5", "delete campaign 9 clicks.now",
		// A name that is none.
		"delete the customers called yesterday", "delete the customers called twice", "delete the customers called back", "delete the campaign named above", "delete the campaign named earlier",
		"delete the campaign named wrongly", "delete the campaign called off",
		// For every account, and the wrong side of the day.
		"delete my clicks older than 90 days", "delete clicks older than 90 days in my account", "wipe my click data", "turn off isp lookup for me", "set my retention to 30 days", "delete my old clicks",
		"delete click data ago", "delete click data than", "delete december click data",
		// One, where the command acts on all.
		"stop this agent", "stop that agent", "stop an agent", "resume that agent", "unblock an agent", "reset those subids", "clear those conversions of campaign 5", "replace those rules of rotator 3",
		"delete those old clicks", "delete these clicks before may", "stop the agent i made by mistake", "stop the agent i no longer use", "stop the agent that is losing money",
		"stop the assistant that leaked", "resume the agent i made", "clear the conversions of campaign 5 i added yesterday", "reset the subids i added by mistake",
		// What comes before "of" is part of it.
		"delete conversion 88 of subid 123", "delete conversions 4 and 5 of subid 9", "delete the old conversions of subid 123", "delete the old data of customer 7", "delete the wrong data of customer 7",
		"delete data 5 of customer 7", "delete a click from campaign 5",
		// Told, not ordered.
		"stops the agent", "wipes click data", "deletes campaign 4", "# stop the agent", "-- wipe click data", "\"stop the agent\"", "yes \"delete campaign 5\"", "stop the \"agent\"", "delete campaign 5 :(",
		// The verb means something else too.
		"i want to join the company", "add a redirector rule", "how do i add a redirector rule?", "settle the shopify refund", "unlink ad connection 1", "undo a conversion import", "new token for one network",
		"remove prosper202 from 10.0.0.5", "delete prosper202 from bob@example.com", "remove prosper202 from 5", "apply the account mode to saved postback 3", "apply the postback setting to this saved postback",
		"apply the postback setting to all postbacks 3 and 5", "publish offer pool 3", "publish the test offer pool", "publish the offer pool called summer", "rotate postback token 5", "rotate the postback token called clickbank",
		"delete old customer data", "purge the wrong customer data", "remove the old customer personal data",
		"delete the customers called recently", "delete the customers called friday", "delete the campaigns named identically", "delete the campaign named incorrectly", "delete the campaign named same",
		"delete the campaigns called summer", "delete the campaign called now", "delete the campaign called for", "pause the experiment called hero@17:30", "delete the campaign called summer/clicks", "delete the user called bob/api-keys",
		"delete the campaign called summer.nevermind", "delete campaign 4 \"clicks\"", "delete \"campaign 5\"",
		"wants to delete campaign 5", "needs to erase customer 5", "helps me delete campaign 5", "his delete campaign 5",
		"replace a.com with b.com in this offer url", "swap offer urls 5 and 6", "clear all campaign subids", "rewrite all rotator rules", "remove the change i made by mistake", "delete the change the agent made", "cancel the change",
		"delete old visits", "reset my default settings", "delete my company", "block ai agents", "disable ai in prosper202", "delete the rules of rotator 3", "activate chatgpt ads", "resume the agent again 17",
		"set retention to 30 days 5", "delete the campaign 10.0.0.5", "delete the webhook bob@example.com", "add a google service account", "delete data older than 90 days",
		"can you merge customers?", "can you delete a user", "could you delete campaigns", "can you stop ai agents?", "can you disable isp lookup?", "will you delete old click data?", "will you delete my api key?",
		"rotate the postback secret", "rotate the secret of saved postback 3", "uninstall prosper202 from vs code", "delete conversion 1,234,567", "close shopify refund 9,100,001",
		"set retention to 30 to 60 days", "set retention to 30 days to 90", "merge customer 7 into", "merge company 4 with", "merge customer 4 into that", "merge company 4 into company 9 into company 12",
		"delete clicks from 2025", "delete clicks from 2024 and 2025", "delete the sales 2025", "delete user 5 permanently", "delete pixel 9 from traffic source 4", "rotate the api key that leaked",
		"undo the upload", "let the agent continue", "let the agent run again", "apply my changes", "dedupe customers",
		"clear subids", "clear all subids", "delete the revenue report", "confirm the change", "enable ai", "turn on ai", "restart the agent", "enable chatgpt ads", "remove prosper202 from code", "delete clicks from",
	} {
		if a := runSearch(tree, []string{q}, 1); a.GoodMatch && needsAnOrder(a.Results[0].Command) {
			t.Errorf("%q is sure of %s", q, a.Results[0].Command)
		}
	}
	for q, want := range map[string]string{
		"delete user api_key": "user apikey delete", "remove rotator rule_id 4": "rotator rule-delete", "delete customer custom_field": "ltv fields delete", "delete the custom field shoe_size": "ltv fields delete",
		"delete user bob@example.com": "user delete", "remove 192.0.2.17 from the click filter": "click-filter list remove", "delete campaigns 4, 5 & 6.": "campaign delete", "delete the landing-page #4": "landing-page delete",
		"delete the campaign called summer please": "campaign delete", "engage the killswitch": "agent-guard kill", "delete campaign \"summer sale\"": "campaign delete", "id like to delete campaign 5": "campaign delete", "p202 campaign delete": "campaign delete",
		"set retention to 30 days": "system retention set", "set the retention period to a year": "system retention set", "delete user apikey 12": "user apikey delete", "delete app com.example.shop": "app delete",
		"apply the postback setting to all postbacks": "conversion saved-postback apply-mode", "publish the offer pools": "ltv offer-pools apply", "merge customers 4 and 9": "ltv customer merge", "merge company 4 into company 9": "ltv company merge",
		"remove prosper202 from claude desktop": "mcp uninstall", "can you delete campaign 5?": "campaign delete", "can you delete my tracker": "tracker delete", "how do i delete a user?": "user delete", "apply change 4": "change apply",
		"approve the change": "change apply", "delete campaigns 4,5,6": "campaign delete", "merge the customers that are the same person": "ltv customer merge", "roll the postback signing secret": "conversion postback-auth rotate", "delete clicks from 192.0.2.17": "click delete", "turn the agent back on": "agent-guard reset", "activate killswitch": "agent-guard kill", "stop my agent": "agent-guard kill", "stop the agents": "agent-guard kill",
		"delete the old clicks": "system retention delete-before", "delete campaign 4. Thanks!": "campaign delete", "delete the customer's data": "ltv customer erase", "delete the conversions of subid 123": "conversion delete-subids",
	} {
		if a := runSearch(tree, []string{q}, 1); sureOf(tree, q) != want || quietRefusal(a) != "" {
			t.Errorf("%q is sure of %q (%s), want %s", q, sureOf(tree, q), quietRefusal(a), want)
		}
	}
}

// A command that only changes something is no sure answer to a request to stop
// something, to one that is called off or to a question.
func TestSearchIsNotSureOfAChangeNobodyOrdered(t *testing.T) {
	tree := buildCommandTree(rootCmd)
	for _, q := range []string{
		"don't generate an api key", "don't turn on the consent banner", "don't pull chatgpt ads spend", "do not turn cloaking on for campaign 6", "i'd rather not create a chatgpt ads connection",
		"add a user? no", "create a new api key? not yet", "create a tracker nevermind", "add a campaign... nah", "turn on isp lookup? no",
		"cancel the change to the monthly spend cap", "undo the repeat window change", "turn off all click filter checks except the bot check", "turn off the repeat click filter on weekends",
		"turn off all agent limits except the spend cap", "stop learning all settings except this one",
		"did someone reevaluate past clicks under the goal", "can i add a user?", "do i need to add a user", "can i change the user's password?", "should i sync the campaigns from staging to production", "should i switch to the other profile",
	} {
		if a := runSearch(tree, []string{q}, 1); a.GoodMatch && writes(a.Results[0].Command) {
			t.Errorf("%q is sure of %s", q, a.Results[0].Command)
		}
	}
}

// A day is one that has been: "before january 15" said in december may be when
// to do it, and "before 2030" is everything.
func TestAfterDay(t *testing.T) {
	setSearchClock(t, 2026, 6, 10)
	c := commandsByPath()["p202 system retention delete-before"]
	for day, want := range map[string]bool{
		"before today": true, "before yesterday": true, "before march": true, "before 5 march": true, "before march 5": true, "before march 5, 2025": true, "before 2025": true, "before 2026": true, "before june 10": true,
		"before last month": true, "before last december": true, "before the beginning of march": true, "before start march": false, "before 2025 march": false, "before last 90 days": true, "before 5 march 6": false, "before march, 5": false,
		"before march, 2025": true, "before march 2025": true, "before last june": true, "before this month": true, "before the start of the year": true, "before 90 days ago": true, "before a year ago": true, "before 2026-06-10": true,
		"older than 90 days": true, "older than a year": true, "older than 1 week": true, "older than 2025": true,
		"before december": false, "before june 11": false, "before 2027": false, "before march 2027": false, "before 2026-06-11": false, "before 2026-13-45": false, "before last 2025": false, "before last today": false,
		"before 90 days": false, "before a week": false, "older than 0 days": false, "older than 5000": false, "before 1234": false, "before 0": false, "before 40 march": false, "before 5": false, "before monday": false, "before": false, "older than": false, "before the": false,
	} {
		if got := ordersIt("delete the click data "+day, c); got != want {
			t.Errorf("%q is an order: %v, want %v", day, got, want)
		}
	}
	setSearchClock(t, 2026, 12, 25)
	for day, want := range map[string]bool{"before january": false, "before january 5": false, "before february": false, "before last january": true, "before january 2026": true, "before june": true} {
		if got := ordersIt("delete the click data "+day, c); got != want {
			t.Errorf("%q in december is an order: %v, want %v", day, got, want)
		}
	}
}

func setSearchClock(t *testing.T, year int, month time.Month, day int) {
	t.Helper()
	clock := searchClock
	t.Cleanup(func() { searchClock = clock })
	searchClock = func() time.Time { return time.Date(year, month, day, 12, 0, 0, 0, time.UTC) }
}
