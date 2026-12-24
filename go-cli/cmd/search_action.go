package cmd

import (
	"regexp"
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
// beforeAPlainOrder, no negation anywhere, nothing else asked for, and the
// thing it acts on named, with no part of it (namesTheThing).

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

var negations = wordSet("not never without no none nothing zero hardly refuse refusing nobody noone nor neither avoid prevent cannot unable " +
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
	query = strings.NewReplacer("&", " and ", " + ", " and ").Replace(query)
	for i, r := range query {
		if !strings.ContainsRune(",;:.!?()\u2013\u2014\n", r) {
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
	case tokens[j] == "hold": // "hold off on applying it"
		return next == "off"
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
	case "don", "dont", "shouldn", "shouldnt", "mustn", "mustnt", "never", "avoid", "before", "without", "nobody", "noone", "refuse", "refusing", "hold":
		return true
	case "no": // "no one can", "no need to"
		return true
	case "not":
		if j > 1 && tokens[j-2] == "let" { // "let's not"
			return true
		}
		return before == "lets" || before == "do" || before == "to" || before == "should" || before == "must" || before == "please"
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
var doingVerbs = wordSet("send import update publish close clone copy upload edit change modify rename run refund approve apply test simulate set save move sync push make give put replace")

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
		case out.opens == actionMake && !isClauseStart(tokens[i-1]):
			// "Create a webhook that fires on customer delete" asks for none,
			// nor does "add a filter to remove bots".
		default:
			out.takes = true
		}
	}
	if takesItBack(tokens) {
		out.refuses = [actionStop + 1]bool{true, true, true, true}
		out.opens, out.takes, out.notToDo = actionUnknown, false, true
		return out
	}
	out.plain, out.notToDo = readsPlainly(tokens)
	out.partOf, out.takenFrom = namesAPart(tokens, out.plain)
	out.agentMayNotStart, out.agentMayNotStop = agentDirection(tokens)
	out.freesAgent = !out.agentMayNotStart && (out.agentMayNotStop || onlyFrees(tokens)) && !saysNo(tokens) && !questions[tokens[0]]
	return out
}

// takesItBack reports whether a request ends by calling itself off: "delete
// campaign 4? don't".
func takesItBack(tokens []string) bool {
	n := len(tokens)
	return n > 1 && (tokens[n-1] == "dont" || n > 2 && (tokens[n-2] == "don" && tokens[n-1] == "t" || tokens[n-2] == "do" && tokens[n-1] == "not"))
}

// questions are words that open one: "is the kill switch off".
var questions = wordSet("is are was were should does did has have why who when whether what which")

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
	if verb != "rid" && i+1 < len(tokens) && tokens[i+1] == "of" { // "archive of old experiments"
		return "", false
	}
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
		if a := actionWords[tokens[j]]; j > i && tokens[j-1] == "the" && (a == actionDelete || a == actionStop) &&
			(j+1 == len(tokens) || tokens[j+1] == "of") { // "cancel the delete of the change"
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
var doubts = wordSet("failed fails error denied returned maybe once after until unless if when while whether forbidden later soon tomorrow nah jk")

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
		return false // it lifts the kill switch: see freesAgent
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
			"ltv webhooks rotate-secret|user apikey rotate|user identity-key rotate|conversion postback-auth rotate|conversion saved-postback rotate",
		"merge combine join unify consolidate dedupe":          "ltv customer merge|ltv company merge",
		"set replace reorder change edit update rewrite split": "rotator set-rules|maxx experiment set-sections",
		"apply approve accept confirm publish push":            "change apply|ltv offer-pools apply|conversion saved-postback apply-mode",
		"repair fix split move":                                "system traffic-source-owners repair|system traffic-source-owners split",
		"publish launch start":                                 "maxx experiment publish",
		"close settle":                                         "conversion shopify-refunds close",
		"discard reject cancel undo delete remove trash":       "change discard",
		"kill turnon stop pause halt freeze suspend disable deactivate off block shut quit cancel": "agent-guard kill",
		"replace rewrite swap change update edit switch undo revert":                               "campaign replace-url",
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

// sayFor are other words for a command's verb, for reading what a request
// says not to do.
var sayFor = map[string][]string{
	"update":   {"edit", "change", "modify", "set", "rename"},
	"create":   {"add", "make"},
	"simulate": {"test", "send"},
	"upload":   {"import"},
	"import":   {"upload"},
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
	words := strings.Join(append([]string{verbs[0]}, sayFor[verbs[0]]...), " ")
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
		return r.opens != actionDelete // "delete the error log" is not to read it
	}
	if !deletes(path) {
		return takesAwayWord(r.plain)
	}
	return takesAwayWord(r.plain) && !onlyStops[r.plain] && !r.partOf && (!r.takenFrom || commandVerbs(path)[0] == "remove")
}

// thingNames are other words for the things commands act on, by the path of
// the group.
var thingNames = map[string]string{
	"ppc-network": "traffic source", "ppc-account": "ad account", "aff-network": "category affiliate network",
	"campaign": "offer", "landing-page": "lander lp page", "rotator": "redirector redirect", "tracker": "tracking link",
	"text-ad": "ad", "click": "traffic visit", "conversion": "sale lead", "user": "member teammate", "user apikey": "api key",
	"change": "staged pending proposal proposed agent edit update", "agent-guard": "kill switch ai bot robot assistant claude", "maxx experiment": "test", "maxx site": "ingest key", "app integrity credential": "service account",
	"ad-connection": "openai chatgpt ads", "ad-campaign": "chatgpt ad", "conversion shopify-refunds": "shopify refund",
	"ltv fields": "custom field customer", "ltv offer-pools": "offer pool", "ltv integrations": "stripe paddle", "mcp": "claude cursor codex desktop prosper202 connector",
	"system retention": "click data", "app": "mobile", "click-filter list": "ip address filter", "spend sync": "hourly pull chatgpt account",
	"config": "server default", "forecast-event": "event",
}

// aside are words that say which one, not another thing.
var aside = wordSet("old new test duplicate unused wrong bad extra whole entire entry first last latest other same good now again time date day today yesterday " +
	"week month year older record entry entries from before after google facebook meta tiktok microsoft bing chatgpt openai staged pending")

// otherParts are nouns for what a command's thing has, beside the words of
// the commands and flags.
var otherParts = wordSet("session log report history price phone note token secret key copy stat headline subscription delivery upload limit cost order service link expiry expiration restriction permission icon scope label name title description url value amount statu setting")

// thingWords tell the thing a request names from a part of it.
type thingWords struct {
	// parts are the words commands and flags use: in "remove tracker cost",
	// cost is one, and tracker delete is no answer.
	parts map[string]bool
	// summary is what each command that takes away or replaces says of
	// itself, up to its first aside.
	summary map[string]map[string]bool
}

var summaryEnds = regexp.MustCompile(`[(:;,]| and | with `)

func thingWordsOf(tree commandTree) thingWords {
	out, summary := map[string]bool{}, map[string]map[string]bool{}
	add := func(text string) {
		for _, w := range searchTokens(text) {
			out[w] = true
		}
	}
	for i := range tree.Commands {
		c := &tree.Commands[i]
		add(strings.TrimPrefix(c.Path, "p202 "))
		if replacesOrTakesAway(c.Path) {
			summary[c.Path] = termSetOf(searchTokens(summaryEnds.Split(c.Short, 2)[0]))
		}
		for _, f := range c.Flags {
			add(f.Name)
		}
	}
	for w := range otherParts {
		out[w] = true
	}
	return thingWords{parts: out, summary: summary}
}

// joinsTwoThings reports whether "and" stands between two different things
// the command's name speaks of: "delete the api key and the user".
func joinsTwoThings(tokens []string, own, summary map[string]bool) bool {
	before, side := map[string]bool{}, map[string]bool{}
	differ := func() bool {
		if len(before) == 0 || len(side) == 0 {
			return false
		}
		for w := range side {
			if !before[w] {
				return true
			}
		}
		return len(side) < len(before)
	}
	for _, t := range tokens {
		switch {
		case t == "and" || t == "then" || t == clauseBreak:
			if differ() {
				return true
			}
			if len(side) > 0 {
				before, side = side, map[string]bool{}
			}
		case (own[t] || summary[t]) && actionWords[baseOf(t)] == actionUnknown:
			side[t] = true
		}
	}
	return differ()
}

// namesTheThing reports whether the request names what the command acts on,
// and no part of it or other thing: "remove tracker cost" does not ask for
// tracker delete. A plain noun right after the thing is a part of it, known
// or not ("api key expiry"); a word search has never met may be its name.
func namesTheThing(path string, tokens []string, verb string, known thingWords) bool {
	words := strings.Fields(path)[1:]
	group := strings.Join(words[:len(words)-1], " ")
	if group == "" {
		return true
	}
	own := map[string]bool{}
	for _, w := range searchTokens(strings.Join(words, " ") + " " + thingNames[group]) {
		own[w] = true
	}
	thing := wordSet(strings.ReplaceAll(words[len(words)-2], "-", " ") + " " + thingNames[group])
	for _, w := range commandVerbs(path)[1:] { // rule-delete, reset-subids
		thing[stemWord(w)] = true
	}
	if joinsTwoThings(tokens, own, known.summary[path]) {
		return false
	}
	if group == "click-filter list" && strings.Contains(strings.Join(tokens, " "), "from the click") && !containsString(tokens, "filter") {
		return false // off the click, not off the filter
	}
	named, after := false, false // after: right behind the thing
	for _, t := range tokens {
		if named && (t == "called" || t == "named" || t == "titled") {
			break
		}
		behind := after
		after = thing[t] || behind && isNumber(t)
		named = named || thing[t]
		switch base := baseOf(t); {
		case own[t], searchStopwordSet[t], courtesies[t], beforeAPlainOrder[t], aside[t], isNumber(t), t == clauseBreak, len(t) < 2:
		case sureVerbs[base], base == verb, sharesWord(askedInOwnWords[path], " "+base+" "), actionWords[base] == actionDelete, actionWords[base] == actionStop:
		case known.summary[path][t] && (!otherParts[t] || !deletes(path)): // rotate replaces a token
		case known.parts[t], behind && loadedSearchIndex().has(t):
			return false
		}
	}
	return named
}

// replacesOrTakesAway reports whether a command needs to be asked for
// plainly.
func replacesOrTakesAway(path string) bool {
	return takesAway(path) || askedInOwnWords[path] != ""
}

// liftNamedThing moves first the command that takes away or replaces exactly
// what the request names, when the first one does so to another thing.
func liftNamedThing(ranked []tableScore, tokens []string, said statedRequest, known thingWords) {
	if len(ranked) == 0 || !replacesOrTakesAway(ranked[0].command) || namesTheThing(ranked[0].command, tokens, said.plain, known) {
		return
	}
	for i := 1; i < min(actionDepth, len(ranked)); i++ {
		p := ranked[i].command
		if replacesOrTakesAway(p) && said.mentions(p) && !said.rulesOut(p) && namesTheThing(p, tokens, said.plain, known) {
			moveFirst(ranked, i)
			return
		}
	}
}

func moveFirst(ranked []tableScore, i int) {
	lifted := ranked[i]
	copy(ranked[1:i+1], ranked[:i])
	ranked[0] = lifted
}

// writeVerbs are the verbs of commands that change something.
var writeVerbs = wordSet("create add update upsert send install clone import upload record set rename publish close run simulate activate enable " +
	"retry resend assign connect event edit apply repair mark")

func writes(path string) bool {
	for _, v := range commandVerbs(path) {
		if writeVerbs[v] {
			return true
		}
	}
	return false
}

// onlyNamesAThing reports whether a request says nothing but what a command
// that changes something acts on: "destination" asks for no new one.
func onlyNamesAThing(path string, terms []string) bool {
	words := strings.Fields(path)[1:]
	if !writes(path) || len(words) < 2 {
		return false
	}
	group := strings.Join(words[:len(words)-1], " ")
	own := termSetOf(searchTokens(group + " " + thingNames[group] + " " + strings.Join(commandVerbs(path)[:len(commandVerbs(path))-1], " ")))
	for _, t := range terms {
		if !own[t] {
			return false
		}
	}
	return true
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
		fits = func(p string) bool { return !replacesOrTakesAway(p) }
	case said.rulesOut(first) && agentOpposite[first] != "" && !said.rulesOut(agentOpposite[first]):
		fits = func(p string) bool { return p == agentOpposite[first] }
	case said.rulesOut(first):
		fits = func(p string) bool { return !said.rulesOut(p) && said.mentions(p) }
	case (said.opens == actionDelete || said.opens == actionStop) && makes(first, said.opens == actionStop):
		beside := first[:strings.LastIndexByte(first, ' ')+1]
		fits = func(p string) bool { return takesAway(p) && !said.rulesOut(p) && strings.HasPrefix(p, beside) }
		depth = actionDepth
	case !said.mentions(first):
		fits = func(p string) bool { return said.mentions(p) && !said.rulesOut(p) }
		if !said.notToDo { // which asks for no change at all, whatever leads
			limit = ranked[0].score - unaskedLead
			depth = actionDepth
		}
	default:
		return
	}
	for i := 1; i < min(depth, len(ranked)); i++ {
		if ranked[i].score < limit {
			return
		}
		if fits(ranked[i].command) {
			moveFirst(ranked, i)
			return
		}
	}
}
