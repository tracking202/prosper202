package cmd

import (
	"strings"
	"unicode"
	"unicode/utf8"
)

// Commands that do opposite things to one thing (create and delete, connect
// and disconnect) share nearly every word, and a learned table knows them
// only by the few they don't. A wrong delete is the worst answer search could
// give, so what a request says to do is read apart from the table and checked
// after the ranking:
//
//   - it opens with "add", "connect", "turn on"... and does not go on to ask
//     for something to be taken away: no command that takes something away
//     comes first;
//   - it says not to do a thing: the command that does it does not come first;
//   - it opens with "delete", "stop", "turn off"...: a command that makes or
//     turns on a thing does not come before the one beside it that takes the
//     same thing away;
//   - it does not ask to take a thing away: a command that does comes first
//     only with a clear lead.
//
// Words can say no in more ways than a list holds, so the confident answer is
// held to more: a command that takes something away, or replaces something
// for good (askedInOwnWords), is one only to a plain order ("please delete
// tracker 9", "how do i revoke a key"): the verb first but for the words in
// beforeAPlainOrder, no negation anywhere, and nothing else asked for.

type requestAction int

const (
	actionUnknown requestAction = iota
	actionMake
	actionDelete
	actionStop
)

var actionWords = func() map[string]requestAction {
	out := map[string]requestAction{}
	for a, words := range map[requestAction]string{
		actionMake: "add create new connect start resume enable activate register invite publish launch restore unpause " +
			"reactivate reconnect install link hook begin",
		actionDelete: "delete remove erase wipe purge trash discard revoke disconnect unlink unhook detach scrap drop rid ditch " +
			"unset unregister forget clear uninstall untag nuke",
		actionStop: "stop pause halt disable deactivate kill cancel undo reset freeze suspend block archive end quit shut",
	} {
		for _, w := range strings.Fields(words) {
			out[w] = a
		}
	}
	out["set up"] = actionMake // the compound searchTokens makes of it
	return out
}()

// plainVerbs are take-away words that are nothing but a verb, and so ask for
// it wherever they stand. The rest ("drop", "end", "clear", "block") are also
// nouns or tell what happened, and count only where an order stands.
var plainVerbs = map[string]bool{"delete": true, "remove": true, "erase": true, "wipe": true, "revoke": true, "disconnect": true,
	"uninstall": true, "disable": true, "deactivate": true, "nuke": true, "rid": true, "unset": true, "unregister": true, "untag": true, "discard": true}

// beforeAnOrder are the words an order follows: "i want to stop", "can you
// clear", "then pause".
var beforeAnOrder = map[string]bool{"to": true, "and": true, "then": true, "or": true, "but": true, "please": true, "you": true, "i": true, "we": true,
	"must": true, "should": true, "will": true, "just": true, "let": true, "now": true, "also": true, "it": true, "them": true, "one": true, "ones": true,
	clauseBreak: true}

// A verb and its particle, which may have the thing between them: "take the
// old app off", "turn it back on". The nearest particle is the verb's: "turn
// off the campaign on openai" turns it off.
var actionPhrases = []struct {
	verbs, particles string
	action           requestAction
}{
	{"turn switch power", "on", actionMake},
	{"hook", "up", actionMake},
	{"turn switch shut power", "off down", actionStop},
	{"take throw", "out off away down gone back", actionDelete},
	{"pull peel strip", "out off", actionDelete},
}

// loosePlaces: "drop a pixel on the page" puts it there.
var loosePlaces = map[string]bool{"on": true, "onto": true, "into": true, "in": true}

// particleReach is how many words may stand between a verb and its particle.
const particleReach = 6

// pronouns: "get it out" takes a thing away, "get the report out" does not.
var pronouns = map[string]bool{"it": true, "them": true, stemWord("this"): true, "that": true, "these": true, "those": true}

func phraseAt(tokens []string, i int) requestAction {
	if tokens[i] == "get" && i+2 < len(tokens) && pronouns[tokens[i+1]] {
		if n := tokens[i+2]; n == "out" || n == "off" || n == "gone" || n == "away" {
			return actionDelete
		}
	}
	for n, next := range tokens[i+1:] {
		if n > particleReach || next == clauseBreak {
			break
		}
		if tokens[i] == "drop" && n > 0 && loosePlaces[next] {
			return actionMake
		}
		for _, p := range actionPhrases {
			if containsString(strings.Fields(p.verbs), tokens[i]) && containsString(strings.Fields(p.particles), next) {
				return p.action
			}
		}
	}
	return actionUnknown
}

var negations = wordSet("not never without no none nothing zero hardly nobody noone nor neither avoid prevent cannot unable " +
	"dont doesnt didnt cant couldnt wont wouldnt shouldnt mustnt isnt arent wasnt werent neednt")

// wordSet are the words as searchTokens gives them.
func wordSet(words string) map[string]bool {
	out := map[string]bool{}
	for _, w := range strings.Fields(words) {
		out[stemWord(w)] = true
	}
	return out
}

// clauseBreak stands between clauses in requestWords.
const clauseBreak = ","

// requestWords are searchTokens with a clauseBreak where punctuation ends a
// clause: "it doesn't work, delete it" does ask for a delete.
func requestWords(query string) []string {
	var out []string
	start := 0
	add := func(clause string) {
		if words := searchTokens(clause); len(words) > 0 {
			if len(out) > 0 {
				out = append(out, clauseBreak)
			}
			out = append(out, words...)
		}
	}
	for i, r := range query {
		if !strings.ContainsRune(",;:.!?\u2013\u2014\n", r) {
			continue
		}
		after := i + utf8.RuneLen(r)
		if next, _ := utf8.DecodeRuneInString(query[after:]); strings.ContainsRune(",;:.!?", r) && after < len(query) && !unicode.IsSpace(next) {
			continue // 1.9.81, 10:30
		}
		add(query[start:i])
		start = after
	}
	add(query[start:])
	return out
}

// openers are words before the one a request opens with: "help me add",
// "no, throw it away".
var openers = map[string]bool{"help": true, "let": true, "no": true, "ok": true, "yes": true, "now": true, "also": true, "then": true}

// baseVerb is the verb the word at i is a form of, "" when it is none.
func baseVerb(w string) string {
	if _, ok := actionWords[w]; ok {
		return w
	}
	for _, base := range inflectedBases(w) {
		if _, ok := actionWords[base]; ok {
			return base
		}
	}
	return ""
}

// actionAt is the action the word at i states, in whatever form ("deleting").
func actionAt(tokens []string, i int) requestAction {
	if a := phraseAt(tokens, i); a != actionUnknown {
		return a
	}
	return actionWords[baseVerb(tokens[i])]
}

// orders reports whether the action at i is something the request asks for:
// it opens the request, follows a word an order follows, or is nothing but a
// verb. A past form ("removed", "stopped") tells what happened.
func orders(tokens []string, i int, opening bool) bool {
	w := tokens[i]
	if strings.HasSuffix(w, "ed") && baseVerb(w) != w {
		// "If we deleted everything before May" asks what it would do.
		return i > 1 && tokens[i-2] == "if"
	}
	if i > 0 && (determiners[tokens[i-1]] || tokens[i-1] == "a" || tokens[i-1] == "an") {
		return false // "the drop", "a stop"
	}
	if i+1 < len(tokens) && !plainVerbs[w] && phraseAt(tokens, i) == actionUnknown {
		switch tokens[i+1] {
		case "in", "of", "date", "rate", "time", "list": // "drop in sales", "end date"
			return false
		}
	}
	return opening || plainVerbs[w] || i > 0 && beforeAnOrder[tokens[i-1]] || containsString(tokens[:i], "make") // "make it stop"
}

// negates reports whether the word at j is a negation. searchTokens splits
// "shouldn't" into "shouldn" and "t".
func negates(tokens []string, j int) bool {
	next := ""
	if j+1 < len(tokens) {
		next = tokens[j+1]
	}
	switch {
	case next == "t" && (strings.HasSuffix(tokens[j], "n") || tokens[j] == "can"):
		return true
	case tokens[j] == "rather" || tokens[j] == "instead":
		return next == "than" || next == "of"
	case tokens[j] == "no" && j == 0: // "no, delete it" is not "no need to"
		return next == "need" || next == "one"
	case tokens[j] == "from": // "stop them from deleting it"
		return next == "being" || strings.HasSuffix(next, "ing") && actionAt(tokens, j+1) != actionUnknown
	}
	if tokens[j] == "before" { // "show it before i apply it", "before deleting"
		return next == "i" || next == "we" || next == "you" || strings.HasSuffix(next, "ing")
	}
	return negations[tokens[j]]
}

// tellsNotTo reports whether the negation at j tells search not to, where
// "can't add a user" says that something fails.
func tellsNotTo(tokens []string, j int) bool {
	before := ""
	if j > 0 {
		before = tokens[j-1]
	}
	switch tokens[j] {
	case "don", "dont", "shouldn", "shouldnt", "mustn", "mustnt", "never", "avoid", "before", "without":
		return true
	case "not":
		return before == "do" || before == "to" || before == "should" || before == "must" || before == "please"
	}
	return false
}

// negationReach is how many words before an action a negation may stand, not
// counting those of "don't ever go ahead and".
const negationReach = 6

var betweenNegationAndVerb = wordSet("t ever be get go ahead and")

// negatedAt reports whether a negation stands before the word at i, in its
// clause, and whether it is one that tells search not to.
func negatedAt(tokens []string, i int) (negated, told bool) {
	left := negationReach
	for j := i - 1; j >= 0 && left > 0 && tokens[j] != clauseBreak && tokens[j] != "but"; j-- {
		if negates(tokens, j) {
			return true, tellsNotTo(tokens, j)
		}
		if !betweenNegationAndVerb[tokens[j]] {
			left--
		}
	}
	return false, false
}

// determiners make a noun of the word after them: "the link", "my new goal".
var determiners = map[string]bool{"the": true, "my": true, "our": true, "their": true, stemWord("this"): true, "that": true, "these": true, "those": true}

// statedRequest is what a request says about adding and taking away.
type statedRequest struct {
	opens   requestAction // the action it opens with
	takes   bool          // it asks somewhere to delete or stop something
	refuses [actionStop + 1]bool
	// verbs it says, and verbs it says not to do, each between spaces.
	says, not string
	// plain is the verb of a request that is one plain order, "" for any
	// other: "off" for "turn it off", "turnon" for "turn it on".
	plain   string
	notToDo bool // it opens by saying not to do something
	// partOf: it names a part of a thing ("the name of campaign 4"). takenFrom:
	// it names what a thing is taken from ("remove the payout from campaign
	// 4"). Neither is to delete the thing.
	partOf, takenFrom bool
	// agentMayNotStart, agentMayNotStop: agent-guard reset, or kill, would do
	// the opposite of what it asks.
	agentMayNotStart, agentMayNotStop bool
	freesAgent                        bool // it asks to let the agent go
}

// beforeAPlainOrder are the words that may stand before the verb of one.
var beforeAPlainOrder = wordSet("please pls can could would you i we me us want need like to help let go ahead and just now ok okay yes hey hi so " +
	"how do id ill bulk lets d ll the a also then")

// doingVerbs change something, beside those that add or take away.
var doingVerbs = wordSet("send import update publish close clone copy upload edit change run refund approve apply test simulate set save move sync push make give put replace")

// sureVerbs leave no doubt that a thing is to go.
var sureVerbs = wordSet("delete remove erase wipe purge trash discard revoke disconnect unlink unhook rid nuke unset unregister clear uninstall untag " +
	"stop pause halt disable deactivate cancel undo reset archive")

// baseOf is the word a command would use for w: "applying" is apply.
func baseOf(w string) string {
	for _, base := range append([]string{w}, inflectedBases(w)...) {
		if ownWordList[base] || doingVerbs[base] || baseVerb(base) == base {
			return base
		}
	}
	return w
}

func isClauseStart(t string) bool {
	return t == clauseBreak || t == "and" || t == "then" || t == "but"
}

func statedActions(tokens []string) statedRequest {
	out := statedRequest{says: " ", not: " "}
	opened := false
	for i, t := range tokens {
		if isClauseStart(t) {
			continue
		}
		if t == "called" || t == "named" || t == "titled" {
			break // what follows is a name
		}
		a := actionAt(tokens, i)
		negated, told := negatedAt(tokens, i)
		switch {
		case !negated:
			out.says += baseOf(t) + " "
		case told:
			out.not += baseOf(t) + " "
		}
		opening := !opened && !searchStopwordSet[t] && !openers[t]
		ordered := a != actionUnknown && orders(tokens, i, opening)
		if opening {
			opened = true
			if !negated && ordered {
				out.opens = a
			}
		}
		switch {
		case a == actionUnknown:
		case negated:
			out.refuses[a] = out.refuses[a] || told || a == actionDelete
		case !ordered || a == actionMake:
		case out.opens == actionMake && !isClauseStart(tokens[i-1]) && !beforeAnOrder[tokens[i-1]]:
			// "Create a webhook that fires on customer delete" asks for none.
		default:
			out.takes = true
		}
	}
	out.plain, out.notToDo = readsPlainly(tokens)
	out.partOf, out.takenFrom = namesAPart(tokens, out.plain)
	out.agentMayNotStart, out.agentMayNotStop = agentDirection(tokens)
	out.freesAgent = !out.agentMayNotStart && (out.agentMayNotStop || onlyFrees(tokens)) && !saysNo(tokens)
	return out
}

// To stop the agent is agent-guard kill, and to stop the kill switch is
// agent-guard reset: the verb is the same, so what it acts on decides.
var (
	agentWords = wordSet("agent agents ai bot bots robot assistant claude automation automations")
	// brakeWords name the kill switch, or what it does to the agent.
	brakeWords = wordSet("switch killswitch brake brakes freeze block lock hold stop pause halt suspension restriction ban")
	// freeing are verbs that let the agent go, whatever they act on.
	freeing     = wordSet("unblock unfreeze unlock unsuspend unpause lift release")
	startsAgain = wordSet("restart reenable")
	stopsAgent  = wordSet("stop pause halt disable deactivate kill freeze suspend block end shut quit cancel")
	// besideAThing are the words between a verb and what it acts on.
	besideAThing = wordSet("the my our a an all any this that these those of off down on back up again emergency kill safety tripped s every")
	itself       = wordSet("it them that this")
	letsGo       = wordSet("let allow permit restore reset back")
)

var agentOpposite = map[string]string{"p202 agent-guard kill": "p202 agent-guard reset", "p202 agent-guard reset": "p202 agent-guard kill"}

func anyForm(set map[string]bool, w string) bool {
	if set[w] {
		return true
	}
	for _, base := range inflectedBases(w) {
		if set[base] {
			return true
		}
	}
	return false
}

// isBrakeAt reports whether the word at i names the kill switch. "Switch off"
// and "stop the" are verbs unless a word before makes a noun of them.
func isBrakeAt(tokens []string, i int) bool {
	if !brakeWords[tokens[i]] {
		return false
	}
	switch tokens[i] {
	case "brake", "killswitch", "suspension", "restriction":
		return true
	}
	if i == 0 {
		return false
	}
	before := tokens[i-1]
	return determiners[before] || before == "kill" || before == "emergency" || before == "safety" || before == "tripped"
}

// isBrakeAfter reports whether the word at j, after a verb and perhaps the
// agent, is a noun for what holds the agent: "the agent block", but not the
// second verb of "stop the agent block it" or "stop stop the agent".
func isBrakeAfter(tokens []string, j int) bool {
	switch tokens[j] {
	case "stop", "pause", "halt", "freeze", "block", "lock", "hold":
		if isBrakeAt(tokens, j) {
			return true
		}
		return tokens[j] != "stop" && tokens[j] != "halt" && agentWords[tokens[j-1]] &&
			(j+1 == len(tokens) || tokens[j+1] == clauseBreak || tokens[j+1] == "please" || tokens[j+1] == "now")
	}
	return brakeWords[tokens[j]]
}

// actsOn reads what the verb at i acts on: the agent, the kill switch, or
// neither. For "it", that is what the words before name; both is unclear.
func actsOn(tokens []string, i int) (agent, brake bool) {
	for j := i + 1; j < len(tokens) && tokens[j] != clauseBreak; j++ {
		t := tokens[j]
		switch {
		case agentWords[t]:
			agent = true
		case isBrakeAfter(tokens, j), !agent && strings.HasSuffix(t, "ing") && anyForm(brakeWords, t): // "the agent block", "stop blocking"
			return false, true
		case itself[t] && !agent && (j+1 == len(tokens) || !agentWords[tokens[j+1]] && !brakeWords[tokens[j+1]]):
			for k := range tokens[:i] {
				agent = agent || agentWords[tokens[k]]
				brake = brake || isBrakeAt(tokens, k)
			}
			return agent, brake
		case !besideAThing[t]:
			return agent, false
		}
	}
	return agent, false
}

// agentDirection reports whether the first order in a request is to stop the
// agent (or anything but the kill switch), and whether it is to let it go.
func agentDirection(tokens []string) (stop, start bool) {
	for i, t := range tokens {
		if negated, told := negatedAt(tokens, i); negated {
			if told && (freeing[t] || startsAgain[t] || letsGo[t] || actionAt(tokens, i) == actionMake) {
				if agent, brake := actsOn(tokens, i); agent && !brake {
					return true, false // "do not turn the agent back on"
				}
			}
			continue
		}
		first := i == 0 || isClauseStart(tokens[i-1]) || beforeAPlainOrder[tokens[i-1]]
		if freeing[t] && first {
			return false, true
		}
		if t == "off" || t == "on" || t == "offline" {
			// "Agent off", "kill switch on", "cut off the bot", "put the bot on hold".
			if i == 0 {
				continue
			}
			next := clauseBreak
			if i+1 < len(tokens) {
				next = tokens[i+1]
			}
			if t == "on" && (next == "pause" || next == "hold") && tokens[0] == "put" {
				return true, false
			}
			brake := isBrakeAt(tokens, i-1)
			agent := !brake && (agentWords[tokens[i-1]] || tokens[i-1] == "cut")
			if agent && t == "on" && next != clauseBreak && next != "please" && next != "now" && next != "again" {
				continue // "the agent on campaign 5"
			}
			if brake || agent {
				return agent == (t != "on"), agent == (t == "on")
			}
			continue
		}
		a := actionAt(tokens, i)
		makes := a == actionMake || startsAgain[t]
		stops := a == actionStop && (stopsAgent[baseVerb(t)] || baseVerb(t) == "")
		if !makes && !stops && a != actionDelete || isBrakeAt(tokens, i) || i > 0 && determiners[tokens[i-1]] || strings.HasSuffix(t, "ed") {
			continue
		}
		if i+1 < len(tokens) && (tokens[i+1] == "switch" || tokens[i+1] == "is" || tokens[i+1] == "was") {
			continue // "kill switch on", "the pause is over"
		}
		switch agent, brake := actsOn(tokens, i); {
		case agent && brake:
			return true, true
		case brake:
			return makes, !makes
		case agent:
			return !makes, makes
		case stops && (first || orders(tokens, i, false)):
			return true, false
		}
	}
	return false, false
}

// readsPlainly is the verb of one plain order to take something away or
// replace it, "" for any other request, and whether the request opens by
// saying not to do something.
func readsPlainly(tokens []string) (plain string, notToDo bool) {
	i := 0
	for i < len(tokens) && (beforeAPlainOrder[tokens[i]] || tokens[i] == "get" && i+1 < len(tokens) && tokens[i+1] == "rid") && !negates(tokens, i) {
		i++
	}
	if i == len(tokens) {
		return "", false
	}
	if negates(tokens, i) && tellsNotTo(tokens, i) {
		for _, t := range tokens[i+1 : min(len(tokens), i+5)] {
			if base := baseOf(t); doingVerbs[base] || ownWordList[base] || actionWords[base] != actionUnknown {
				return "", true
			}
		}
	}
	if i > 0 && tokens[0] == "do" { // "do we publish it"
		return "", false
	}
	verb := baseOf(tokens[i])
	switch a := phraseAt(tokens, i); {
	case tokens[i] != verb && strings.HasSuffix(tokens[i], "ed"):
		return "", false
	case a == actionStop:
		verb = "off"
	case a == actionMake && (verb == "turn" || verb == "switch"):
		verb = "turnon"
	case !sureVerbs[verb] && !ownWordList[verb]:
		return "", false
	}
	for j := range tokens {
		if negates(tokens, j) || doubts[tokens[j]] {
			return "", false
		}
		if j > i && isClauseStart(tokens[j-1]) {
			a, base := actionAt(tokens, j), baseOf(tokens[j])
			together := takesAwayWord(verb) && (a == actionDelete || a == actionStop)
			if !together && (a != actionUnknown || doingVerbs[base] || ownWordList[base]) {
				return "", false
			}
		}
	}
	return verb, false
}

// doubts are words that make an order something else: "delete tracker 9
// failed", "delete it once i say so".
var doubts = wordSet("failed fails error denied returned maybe once after until unless if when while whether later soon tomorrow nah jk")

func namesAPart(tokens []string, verb string) (partOf, takenFrom bool) {
	for i, t := range tokens {
		switch t {
		case "of":
			partOf = true
		case "s": // "the api key's name"
			partOf = partOf || i+1 < len(tokens)
		case "on":
			takenFrom = true
		case "from": // "delete clicks from monday" is to delete them
			takenFrom = takenFrom || verb == "remove" || verb == "clear" || verb == "erase" || verb == "wipe"
		}
	}
	return partOf, takenFrom
}

// onlyStops are the verbs that ask for less than a delete.
var onlyStops = wordSet("off stop pause halt disable deactivate cancel undo reset archive")

func takesAwayWord(verb string) bool {
	return verb == "off" || sureVerbs[verb]
}

// commandVerbs are the words of a command's own last name: rule-delete is
// rule, delete.
func commandVerbs(path string) []string {
	words := strings.Fields(path)
	return strings.Split(words[len(words)-1], "-")
}

var (
	deleteVerbs = map[string]bool{"delete": true, "remove": true, "erase": true, "clear": true, "revoke": true, "discard": true, "uninstall": true}
	stopVerbs   = map[string]bool{"kill": true, "disable": true, "pause": true, "unset": true, "undo": true, "archive": true, "reset": true}
	makeVerbs   = map[string]bool{"create": true, "add": true, "enable": true, "connect": true, "activate": true, "apply": true, "install": true}
)

func deletes(path string) bool {
	v := commandVerbs(path)
	return deleteVerbs[v[0]] || v[len(v)-1] == "delete"
}

func takesAway(path string) bool {
	if path == "p202 agent-guard reset" {
		return false // it lifts the kill switch
	}
	return deletes(path) || stopVerbs[commandVerbs(path)[0]]
}

// makes reports whether a command makes or turns on a thing. "Stop counting
// clicks from this address" is click-filter list add, so for a request to
// stop something an add is no contradiction.
func makes(path string, stopping bool) bool {
	v := commandVerbs(path)
	if stopping && v[0] == "add" {
		return false
	}
	return makeVerbs[v[0]] || strings.HasSuffix(path, " set-default")
}

// askedInOwnWords are commands that end or replace something, though a delete
// or stop word is not how they are asked for: each with the words that are.
var askedInOwnWords = func() map[string]string {
	out := map[string]string{}
	for words, paths := range map[string]string{
		"rotate roll regenerate renew replace cycle reset swap revoke expire": "app rotate-token|maxx site rotate-ingest|" +
			"ltv webhooks rotate-secret|user apikey rotate|user identity-key rotate|conversion postback-auth rotate",
		"merge combine join unify consolidate dedupe":          "ltv customer merge|ltv company merge",
		"set replace reorder change edit update rewrite split": "rotator set-rules|maxx experiment set-sections",
		"apply approve accept confirm publish push":            "change apply|ltv offer-pools apply",
		"repair fix split move":                                "system traffic-source-owners repair|system traffic-source-owners split",
		"publish launch start":                                 "maxx experiment publish",
		"close settle":                                         "conversion shopify-refunds close",
		"discard reject cancel undo delete remove trash":       "change discard",
		"kill turnon stop pause halt freeze suspend disable deactivate off block shut quit cancel": "agent-guard kill",
		"set change keep delete purge limit extend shorten schedule":                               "system retention set",
	} {
		for _, p := range strings.Split(paths, "|") {
			out["p202 "+p] = words
		}
	}
	return out
}()

var ownWordList = func() map[string]bool {
	out := map[string]bool{}
	for _, words := range askedInOwnWords {
		for _, w := range strings.Fields(words) {
			out[w] = true
		}
	}
	return out
}()

func sharesWord(words, spaced string) bool {
	for _, w := range strings.Fields(words) {
		if strings.Contains(spaced, " "+w+" ") {
			return true
		}
	}
	return false
}

// rulesOut reports whether the request says not to do what the command does.
func (r statedRequest) rulesOut(path string) bool {
	refused := func(a requestAction) bool { return r.refuses[a] && r.opens != a }
	verbs := commandVerbs(path)
	switch {
	case r.agentMayNotStart && path == "p202 agent-guard reset", r.agentMayNotStop && path == "p202 agent-guard kill":
		return true
	case refused(actionDelete) && deletes(path),
		refused(actionStop) && stopVerbs[verbs[0]] && takesAway(path),
		refused(actionMake) && makes(path, false):
		return true
	}
	words := verbs[0]
	if own, ok := askedInOwnWords[path]; ok {
		words = own
	}
	return sharesWord(words, r.not) && !sharesWord(words, r.says)
}

// mentions reports whether the request asks anywhere for what the command
// does, which only one that takes something away or replaces it needs.
func (r statedRequest) mentions(path string) bool {
	if words, ok := askedInOwnWords[path]; ok {
		return sharesWord(words, r.says)
	}
	return !takesAway(path) || r.takes
}

// asksFor reports whether the command can be a confident answer: a request
// that opens by saying not to do something has none, and one that takes
// something away or replaces it needs a plain order for that.
func (r statedRequest) asksFor(path string) bool {
	if r.notToDo || r.rulesOut(path) {
		return false
	}
	if path == "p202 agent-guard reset" {
		return r.freesAgent
	}
	if words, ok := askedInOwnWords[path]; ok {
		return r.mentions(path) && r.plain != "" && sharesWord(words, " "+r.plain+" ")
	}
	if !takesAway(path) {
		return true
	}
	if !deletes(path) {
		return takesAwayWord(r.plain)
	}
	return takesAwayWord(r.plain) && !onlyStops[r.plain] && !r.partOf && (!r.takenFrom || commandVerbs(path)[0] == "remove")
}

// actionDepth is how far down the ranking a better first result is looked
// for, when the request does not rule the first one out.
const actionDepth = 10

// unaskedLead is the lead a command that takes something away needs when the
// request says nothing about that.
const unaskedLead = 1.5

func saysNo(tokens []string) bool {
	for i := range tokens {
		if negates(tokens, i) {
			return true
		}
	}
	return false
}

// onlyFrees reports whether a request with no clear order still asks to let
// the agent go ("let claude work again"), with no word of stopping in it.
func onlyFrees(tokens []string) bool {
	frees := false
	for i, t := range tokens {
		if t == "only" || t == "lock" || t == "ban" || t == "restrict" || t == "off" || t == "offline" || t == "down" || t == "cut" || anyForm(stopsAgent, t) && !isBrakeAt(tokens, i) && t != "kill" {
			return false
		}
		frees = frees || freeing[t] || startsAgain[t] || letsGo[t] || actionAt(tokens, i) == actionMake
	}
	return frees
}

func isRanked(ranked []tableScore, path string) bool {
	for _, s := range ranked {
		if s.command == path {
			return true
		}
	}
	return false
}

// keepActionInCharge moves another command first when the first one does the
// opposite of what the request says to do.
func keepActionInCharge(ranked []tableScore, said statedRequest) {
	if len(ranked) == 0 {
		return
	}
	if other := agentOpposite[ranked[0].command]; other != "" && said.rulesOut(ranked[0].command) && !said.rulesOut(other) && !isRanked(ranked, other) {
		ranked[0].command = other
		return
	}
	if len(ranked) < 2 {
		return
	}
	first := ranked[0].command
	var fits func(path string) bool
	limit := 0.0 // the least score to lift
	depth := len(ranked)
	switch {
	case said.opens == actionMake && !said.takes && takesAway(first) && !said.asksFor(first):
		fits = func(p string) bool { return !takesAway(p) }
	case said.rulesOut(first) && agentOpposite[first] != "" && !said.rulesOut(agentOpposite[first]):
		fits = func(p string) bool { return p == agentOpposite[first] }
	case said.rulesOut(first):
		fits = func(p string) bool { return !said.rulesOut(p) }
	case (said.opens == actionDelete || said.opens == actionStop) && makes(first, said.opens == actionStop):
		beside := first[:strings.LastIndexByte(first, ' ')+1]
		fits = func(p string) bool { return takesAway(p) && !said.rulesOut(p) && strings.HasPrefix(p, beside) }
		depth = actionDepth
	case !said.mentions(first):
		fits = func(p string) bool { return said.mentions(p) && !said.rulesOut(p) }
		limit = ranked[0].score - unaskedLead
		depth = actionDepth
	default:
		return
	}
	for i := 1; i < min(depth, len(ranked)); i++ {
		if ranked[i].score < limit {
			return
		}
		if fits(ranked[i].command) {
			lifted := ranked[i]
			copy(ranked[1:i+1], ranked[:i])
			ranked[0] = lifted
			return
		}
	}
}
