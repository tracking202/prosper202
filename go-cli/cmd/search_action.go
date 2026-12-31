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
// This only orders the candidates. Words can say no in more ways than a list
// holds, so whether a command that takes something away or replaces it is a
// confident answer is asked of the whole request: see search_order.go.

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
		actionStop: "stop pause halt disable deactivate kill cancel undo revert reverse reset freeze suspend block archive end quit shut",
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
	{"roll", "back", actionStop},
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
			continue // 1.9.80, 10:30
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
	if strings.HasSuffix(w, "ed") {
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
		return before == "lets" || before == "do" || before == "to" || before == "should" || before == "must" || before == "please" || before == "rather"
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
	says, not   string
	notToDo     bool // it opens by saying not to do something
	asksOrTells bool
	verb        string // the one it opens with
	agent       agentWish
}

// beforeAVerb are the words that may stand before the verb of a request.
var beforeAVerb = wordSet("please pls can could would you i we me us want need like to help let go ahead and just now ok okay yes hey hi so " +
	"how do id ill bulk lets s d ll the a also then rather")

// doingVerbs change something, beside those that add or take away.
var doingVerbs = wordSet("send import update publish close clone copy upload edit change modify rename run refund approve apply test simulate set save move sync push make give put replace")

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
	out.notToDo = saysNotToDo(tokens)
	out.asksOrTells, out.verb = asksOrTells(tokens), firstVerb(tokens)
	out.agent = readAgentWish(tokens)
	return out
}

var takeBacks = tokenLists("no|nah|nope|nevermind|never mind|not yet|not now|forget it|scratch that|no thanks|cancel that")

// takesItBack reports whether a request ends by calling itself off: "delete
// campaign 4? don't".
func takesItBack(tokens []string) bool {
	n := len(tokens)
	for _, back := range takeBacks {
		if n > len(back) && startsWith(tokens[n-len(back):], back) {
			return true
		}
	}
	return n > 1 && (tokens[n-1] == "dont" || n > 2 && (tokens[n-2] == "don" && tokens[n-1] == "t" || tokens[n-2] == "do" && tokens[n-1] == "not"))
}

// To stop the agent is agent-guard kill, and to stop the kill switch is
// agent-guard reset. The verbs are the same, so agentWish counts the words
// that turn the meaning round: "stop", "off", "do not" and the kill switch
// itself each do, once. An odd count is to stop the agent, an even one to let
// it go: "kill switch back on" is one, "turn off the kill switch" two.
type agentWish int

const (
	wishUnclear agentWish = iota
	wishStop
	wishGo
	wishLimits // it is about the limits: "turn off the agent guard"
)

var agentOpposite = map[string]string{"p202 agent-guard kill": "p202 agent-guard reset", "p202 agent-guard reset": "p202 agent-guard kill"}

var (
	agentWords = wordSet("agent ai assistant claude automation")
	// brakeWords are nouns for what holds the agent, after "the" or "kill".
	brakeWords = wordSet("switch killswitch brake freeze block lock hold stop pause halt suspension restriction ban")
	haltWords  = wordSet("stop pause halt disable deactivate kill freeze suspend block end shut quit cancel undo reverse remove clear cut lock hold ban")
	freeWords  = wordSet("unblock unfreeze unlock unsuspend unpause lift release free reset")
	goWords    = wordSet("resume start restart enable reenable activate reactivate restore reinstate let allow permit bring on")
	// particleVerbs say nothing without their particle: "turn off".
	particleVerbs = wordSet("turn switch power take put flip")
	offWords      = wordSet("off offline down out away")
	// asides start what is no longer the order: "so it can work", "from spending".
	asides     = wordSet("so from except until while because since when if after")
	statements = wordSet("is are was were been")
	alarms     = wordSet("emergency safety tripped")
)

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

// isBrakeAt reports whether the word at i is a noun for what holds the agent.
func isBrakeAt(tokens []string, i int) bool {
	switch tokens[i] {
	case "brake", "killswitch", "suspension", "restriction":
		return true
	}
	if i == 0 || !brakeWords[tokens[i]] {
		return false // "stop" and "freeze" are verbs too
	}
	before := tokens[i-1]
	return determiners[before] || before == "kill" || before == "emergency" || before == "safety" || before == "tripped"
}

// readAgentWish is what a request wants of the agent.
func readAgentWish(tokens []string) (wish agentWish) {
	sawAgent, sawBrake, sawLimits, unclear := false, false, false, false
	for start := 0; start < len(tokens); {
		end := start
		for end < len(tokens) && (end == start || !isClauseStart(tokens[end])) {
			end++
		}
		c := readAgentClause(tokens, start, end)
		if c.saysIt && !c.agent && !c.brake && sawBrake { // "the kill switch is on, take it off"
			c.flips++
			unclear = unclear || sawAgent
		}
		sawAgent, sawBrake, sawLimits = sawAgent || c.agent, sawBrake || c.brake, sawLimits || c.limits
		start = end
		if c.flips == 0 && !c.goes || c.states {
			continue
		}
		said := wishGo
		if c.flips%2 == 1 {
			said = wishStop
		}
		unclear = unclear || c.unclear || wish != wishUnclear && wish != said
		wish = said
	}
	switch {
	case sawLimits && !sawAgent && !sawBrake:
		return wishLimits
	case unclear:
		return wishUnclear
	}
	return wish
}

type agentClause struct {
	flips        int
	goes         bool // a word for letting it go
	states       bool // it tells how things are
	unclear      bool
	agent, brake bool // it names them
	saysIt       bool
	limits       bool
}

func readAgentClause(tokens []string, start, end int) agentClause {
	c := agentClause{}
	halts, brakes, freed, hasParticle := 0, 0, false, false
	for i := start; i < end; i++ {
		t := tokens[i]
		ing := strings.HasSuffix(t, "ing")
		happened := strings.HasSuffix(t, "ed") && (anyForm(haltWords, t) || anyForm(freeWords, t) || anyForm(goWords, t) || t == "tripped")
		switch {
		case i+1 < end && t == "kill" && isBrakeAt(tokens, i+1), t == "t", isClauseStart(t):
		case negates(tokens, i):
			c.unclear = c.unclear || !tellsNotTo(tokens, i)
			c.flips++
		case asides[t]:
			end = i
		case t == "only": // "let it only pause"
			c.flips, brakes = 1, 0
			end = i
		case t == "agent" && i+1 < end && tokens[i+1] == "guard":
			c.limits = true // not what they hold
			i++
		case agentWords[t]:
			c.agent = true
		case isBrakeAt(tokens, i):
			c.brake = true
			brakes++
		case statements[t], happened && i > start && !determiners[tokens[i-1]]:
			c.states = true
		case anyForm(freeWords, t):
			c.goes, freed = true, true
		case freed && brakeWords[t], i > start && t == tokens[i-1]: // "lift the agent freeze", "stop stop"
		case anyForm(haltWords, t):
			// "Stop blocking the agent" is two, "stop the agent blocking ads"
			// one, and "stop pause it" anybody's guess.
			c.unclear = c.unclear || halts > 0 && (!ing || c.agent)
			c.flips++
			halts++
			hasParticle = true // "shut down", "cut off" are one
		case offWords[t]:
			if !hasParticle {
				c.flips++
			}
			hasParticle = false
		case particleVerbs[baseOf(t)] || anyForm(particleVerbs, t):
			c.unclear = c.unclear || halts > 0 && c.agent // "stop the agent turning ads off"
			hasParticle = false
		case anyForm(goWords, t):
			c.goes = true
		case t == "it" || t == "them":
			c.saysIt = true
		}
	}
	if !freed { // a lifted kill switch is no longer one
		c.flips += brakes
	}
	return c
}

// saysNotToDo reports whether the request opens by saying not to do
// something.
func saysNotToDo(tokens []string) bool {
	i := 0
	for i < len(tokens) && beforeAVerb[tokens[i]] && !negates(tokens, i) {
		i++
	}
	if i == len(tokens) || !negates(tokens, i) || !tellsNotTo(tokens, i) || tokens[i] == "before" || tokens[i] == "without" {
		return false // "before migrating, export it"
	}
	for _, t := range tokens[i+1:] {
		if t != "t" && t != "ever" && !beforeAVerb[t] {
			return !stateVerbs[baseOf(t)]
		}
	}
	return false
}

// stateVerbs after "don't" say how someone is: "don't know why it failed".
var stateVerbs = wordSet("know see understand have think want get remember find need care trust like recognize recognise believe mind")

// commandVerbs are the words of a command's own last name: rule-delete is
// rule, delete.
func commandVerbs(path string) []string {
	words := strings.Fields(path)
	return strings.Split(words[len(words)-1], "-")
}

var (
	deleteVerbs = map[string]bool{"delete": true, "remove": true, "erase": true, "clear": true, "revoke": true, "discard": true, "uninstall": true, "untag": true}
	stopVerbs   = map[string]bool{"kill": true, "disable": true, "pause": true, "unset": true, "undo": true, "archive": true, "reset": true, "deactivate": true, "rollback": true}
	makeVerbs   = map[string]bool{"create": true, "add": true, "enable": true, "connect": true, "activate": true, "apply": true, "install": true}
)

func deletes(path string) bool {
	v := commandVerbs(path)
	return deleteVerbs[v[0]] || v[len(v)-1] == "delete"
}

func takesAway(path string) bool {
	if path == "p202 agent-guard reset" {
		return false // it lifts the kill switch: see readAgentWish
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
			"ltv webhooks rotate-secret|user apikey rotate|user identity-key rotate|conversion postback-auth rotate|conversion saved-postback rotate|" +
			"extension rotate-credentials|referral key rotate",
		"merge combine join unify consolidate dedupe":             "ltv customer merge|ltv company merge",
		"set replace reorder change edit update rewrite split":    "rotator set-rules|maxx experiment set-sections",
		"apply approve accept confirm publish push":               "change apply|ltv offer-pools apply|conversion saved-postback apply-mode|goal plan apply",
		"apply approve commit confirm resume write save finish":   "ltv reconcile apply",
		"repair fix split move":                                   "system traffic-source-owners repair|system traffic-source-owners split",
		"publish launch start":                                    "maxx experiment publish",
		"dismiss reject decline discard ignore refuse clear turn": "privacy dismiss",
		"roll rollback back undo revert downgrade return":         "extension rollback",
		"close settle": "conversion shopify-refunds close",
		"discard reject cancel undo delete remove trash":                                           "change discard",
		"kill turnon stop pause halt freeze suspend disable deactivate off block shut quit cancel": "agent-guard kill",
		"set add upload save rotate replace update":                                                "app integrity credential set",
		"replace rewrite swap change update edit switch undo revert":                               "campaign replace-url",
		"set change keep delete purge limit extend shorten schedule":                               "system retention set|audit retention set",
		"resume activate reactivate start restart unpause enable launch turnon run":                "ad-campaign activate",
		"write push send apply set change update adjust raise lower increase bid":                  "destination geo-bids",
		"replace update change swap set link unlink edit rotate":                                   "ad-connection update",
		"set change edit update turnon enable activate off stop pause disable deactivate remove":   "destination set-strategy",
		"set replace rewrite change edit update add remove swap":                                   "ad-campaign set-hints",
		"set change update raise lower increase decrease reduce move switch":                       "ad-campaign set-target",
		"create add make": "ad-campaign create-ad-group",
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
	case r.agent == wishLimits && agentOpposite[path] != "":
		return true
	case r.agent == wishStop && path == "p202 agent-guard reset", r.agent == wishGo && path == "p202 agent-guard kill":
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

// leavesOut reports whether a command that takes nothing away is no confident
// answer: to a request to delete or stop something, to one that says not to do
// something, or, when it changes something, to a question or a report.
func (r statedRequest) leavesOut(path string) bool {
	switch {
	case r.notToDo, r.opens == actionDelete: // "delete the error log" is not to read it
		return true
	case r.opens == actionStop && r.verb != "reset": // "reset my password"
		return true
	case !writes(path): // "rotate the token and send it" is not to read it
		return replaceVerbs[r.verb] || r.asksOrTells && changes(r.verb) // "can i set it"
	}
	for _, w := range strings.Fields(r.not) { // "keep the ai out, don't let it change bids"
		if changes(w) {
			return true
		}
	}
	return r.asksOrTells
}

// asksOrTells reports whether a request asks about something, or says how it
// is, and so asks for no change: "who rotated the key", "the key got revoked".
func asksOrTells(tokens []string) bool {
	if len(tokens) > 1 && asksLeave[tokens[0]] && (tokens[1] == "i" || tokens[1] == "we") {
		return true
	}
	if len(tokens) == 0 || changes(firstVerb(tokens)) {
		return false
	}
	if asksFirst[tokens[0]] { // "where do i add one" asks how
		return tokens[0] != "where" || len(tokens) <= 2 || tokens[2] != "i"
	}
	for _, t := range tokens {
		if tellsHowItIs[t] {
			return true
		}
	}
	return false
}

// changes reports whether a verb, as a command would say it, changes
// something.
func changes(verb string) bool {
	return doingVerbs[verb] || writeVerbs[verb] || ownWordList[verb] || actionWords[verb] != actionUnknown
}

// firstVerb is the word a request opens with, after those that may stand
// before a verb, as a command would say it.
func firstVerb(tokens []string) string {
	for i, t := range tokens {
		if !beforeAVerb[t] && t != clauseBreak || negates(tokens, i) {
			return baseOf(t)
		}
	}
	return ""
}

var replaceVerbs = wordSet("rotate roll cycle regenerate renew replace swap merge combine apply approve resume reactivate")

var (
	asksFirst = wordSet("who whose when why what which where did does do is are was were has have had should must show list see view display " +
		"check leave")
	// asksLeave opens a question with "i": "can i add a user".
	asksLeave    = wordSet("can could do should may must")
	tellsHowItIs = wordSet("was were been got must")
)

// thingNames are other words for the things commands act on, by the path of
// the group.
var thingNames = map[string]string{
	"ppc-network": "traffic source", "ppc-account": "ad account", "aff-network": "category affiliate network",
	"campaign": "offer", "landing-page": "lander lp page", "rotator": "redirector redirect", "tracker": "tracking link",
	"text-ad": "ad", "click": "traffic visit", "conversion": "sale lead", "user": "member teammate", "user apikey": "api key",
	"change": "staged pending proposal proposed agent edit update", "agent-guard": "kill switch ai bot robot assistant claude", "maxx experiment": "test", "maxx site": "ingest key", "app integrity credential": "service account",
	"ad-connection": "openai chatgpt ads", "ad-campaign": "chatgpt ad", "conversion shopify-refunds": "shopify refund",
	"ltv fields": "custom field customer", "ltv offer-pools": "offer pool", "ltv integrations": "stripe paddle", "mcp": "claude cursor codex desktop prosper202 connector",
	"destination": "geo google", "system retention": "click data", "app": "mobile", "click-filter list": "ip address filter", "spend sync": "hourly pull chatgpt account",
	"config": "server default", "forecast-event": "event",
}

// needsAnOrder reports whether a command is a confident answer only to a
// whole order for it.
func needsAnOrder(path string) bool {
	return takesAway(path) || askedInOwnWords[path] != "" || path == "p202 agent-guard reset"
}

func commandsByName(tree commandTree) map[string]*commandInfo {
	out := map[string]*commandInfo{}
	for i := range tree.Commands {
		out[tree.Commands[i].Path] = &tree.Commands[i]
	}
	return out
}

// orderedCommand is the command the request is a whole order for, "" when there
// is none. An order for either of two is a sure answer for neither.
func orderedCommand(query string, commands map[string]*commandInfo) string {
	path := ""
	for short := range orderForms {
		c := commands["p202 "+short]
		if c == nil || !ordersIt(query, c) {
			continue
		}
		if path != "" {
			return ""
		}
		path = c.Path
	}
	return path
}

// putOrderedFirst moves first the command the request is a whole order for,
// and reports whether there is one.
func putOrderedFirst(ranked *[]tableScore, query string, commands map[string]*commandInfo) bool {
	path := orderedCommand(query, commands)
	if path == "" {
		return false
	}
	putFirst(ranked, path)
	return true
}

// putFirst moves the command first, adding it when no word ranked it.
func putFirst(ranked *[]tableScore, path string) {
	for i, s := range *ranked {
		if s.command == path {
			moveFirst(*ranked, i)
			return
		}
	}
	*ranked = append([]tableScore{{command: path}}, *ranked...)
}

func moveFirst(ranked []tableScore, i int) {
	lifted := ranked[i]
	copy(ranked[1:i+1], ranked[:i])
	ranked[0] = lifted
}

// writeVerbs are the verbs of commands that change something.
var writeVerbs = wordSet("create add update upsert send install clone import upload record set rename publish close run simulate activate enable " +
	"retry resend assign connect event edit apply repair mark refit revive attach tag backfill pick refresh release hold not setup reevaluate sync use exec")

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

func isRanked(ranked []tableScore, path string) bool {
	for _, s := range ranked {
		if s.command == path {
			return true
		}
	}
	return false
}

// namesABrake tells "enable the kill switch" from "create a filter to remove
// bots", which opens the same way.
func (r statedRequest) namesABrake() bool {
	for _, w := range strings.Fields(r.says) {
		if brakeWords[w] || alarms[w] {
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
	case first == "p202 agent-guard kill" && said.agent == wishStop && (said.opens != actionMake || said.namesABrake()):
		return // "enable the kill switch" makes nothing
	case said.opens == actionMake && !said.takes && takesAway(first):
		fits = func(p string) bool { return !needsAnOrder(p) && !said.rulesOut(p) }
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
