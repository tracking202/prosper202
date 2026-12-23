package cmd

import (
	"strings"
	"unicode"
	"unicode/utf8"
)

// Commands that do opposite things to one thing (create and delete, connect
// and disconnect) share nearly every word, and a learned table knows them
// only by the few they don't. A wrong delete is the worst answer search could
// give, so the action a request states is checked after the ranking:
//
//   - it opens with "add", "connect", "turn on"... and asks for nothing to be
//     taken away: no command that takes something away comes first;
//   - it opens so and also asks to take something away ("add a key and revoke
//     the old one"): such a command may come first, but never as a confident
//     answer;
//   - it says not to delete: no command that deletes comes first;
//   - it opens with "delete", "stop", "turn off"...: a command that makes or
//     turns on a thing does not come before the one beside it that takes the
//     same thing away;
//   - it says nothing about taking away: a command that does comes first only
//     with a clear lead, and never as a confident answer.
//
// For adding, only what the request opens with counts. "Add" further in says
// little about what is wanted ("someone set this up by mistake, get it out"),
// and reading it cost right answers on the example requests.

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
			"unset unregister forget clear uninstall",
		actionStop: "stop pause halt disable deactivate kill cancel undo reset freeze suspend block archive end quit shut",
	} {
		for _, w := range strings.Fields(words) {
			out[w] = a
		}
	}
	out["set up"] = actionMake // the compound searchTokens makes of it
	return out
}()

// A verb and its particle, which may have the thing between them: "take the
// old app off", "turn it back on".
var actionPhrases = []struct {
	verbs, particles string
	action           requestAction
}{
	{"turn switch", "on", actionMake},
	{"hook", "up", actionMake},
	{"turn switch shut", "off down", actionStop},
	{"take pull throw get", "out off away down gone", actionDelete},
}

// particleReach is how many words may stand between a verb and its particle.
const particleReach = 6

var negations = func() map[string]bool {
	out := map[string]bool{}
	for _, w := range strings.Fields("not never without instead rather no nobody noone nor neither avoid prevent cannot unable " +
		"dont doesnt didnt cant couldnt wont wouldnt shouldnt mustnt isnt arent wasnt werent neednt") {
		out[stemWord(w)] = true
	}
	return out
}()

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
var openers = map[string]bool{"help": true, "let": true, "no": true, "ok": true, "yes": true}

// actionAt is the action the word at i states, in whatever form ("deleting").
func actionAt(tokens []string, i int) requestAction {
	for _, p := range actionPhrases {
		if !containsString(strings.Fields(p.verbs), tokens[i]) {
			continue
		}
		for _, next := range tokens[i+1 : min(i+2+particleReach, len(tokens))] {
			if containsString(strings.Fields(p.particles), next) {
				return p.action
			}
		}
	}
	if a, ok := actionWords[tokens[i]]; ok {
		return a
	}
	for _, base := range inflectedBases(tokens[i]) {
		if a, ok := actionWords[base]; ok {
			return a
		}
	}
	return actionUnknown
}

// negates reports whether the word at j is a negation. searchTokens splits
// "shouldn't" into "shouldn" and "t".
func negates(tokens []string, j int) bool {
	next := ""
	if j+1 < len(tokens) {
		next = tokens[j+1]
	}
	switch {
	case next == "t" && strings.HasSuffix(tokens[j], "n"):
		return true
	case tokens[j] == "no" && j == 0: // "no, delete it" is not "no need to"
		return next == "need" || next == "one"
	case tokens[j] == "from": // "stop them from deleting it"
		return next == "being" || strings.HasSuffix(next, "ing") && actionAt(tokens, j+1) != actionUnknown
	}
	return negations[tokens[j]]
}

// negationReach is how many words before an action a negation may stand, not
// counting those of "ever be deleted".
const negationReach = 3

// negatedAt reports whether a negation stands shortly before the word at i,
// in its clause.
func negatedAt(tokens []string, i int) bool {
	left := negationReach
	for j := i - 1; j >= 0 && left > 0 && tokens[j] != clauseBreak; j-- {
		if negates(tokens, j) {
			return true
		}
		if tokens[j] != "ever" && tokens[j] != "be" && tokens[j] != "get" {
			left--
		}
	}
	return false
}

// determiners make a noun of the word after them: "the link", "my new goal".
var determiners = map[string]bool{"the": true, "my": true, "our": true, "their": true, stemWord("this"): true, "that": true, "these": true, "those": true}

// statedRequest is what a request says about adding and taking away.
type statedRequest struct {
	opens  requestAction // the action it opens with
	takes  bool          // it says somewhere to delete or stop something
	spares bool          // it says not to delete
	both   bool          // it opens by asking to make a thing, and takes too
}

func statedActions(tokens []string) statedRequest {
	var out statedRequest
	opened, makesFirst, turnsOn, second := false, false, false, false
	for i, t := range tokens {
		if t == clauseBreak || t == "and" || t == "then" || t == "but" {
			second = true
			continue
		}
		a := actionAt(tokens, i)
		if !opened && !searchStopwordSet[t] && !openers[t] {
			opened = true
			if !negatedAt(tokens, i) {
				out.opens = a
			}
			// "I added it twice, delete one" tells what happened.
			makesFirst = out.opens == actionMake && !strings.HasSuffix(t, "ed") && (i == 0 || !determiners[tokens[i-1]])
			turnsOn = t == "turn" || t == "switch"
			second = false
		}
		switch {
		case a != actionDelete && a != actionStop:
		case !negatedAt(tokens, i):
			out.takes = true
			// What is turned on may be what stops things: "turn on the kill
			// switch".
			out.both = out.both || makesFirst && (second || !turnsOn)
		case a == actionDelete:
			out.spares = true
		}
	}
	return out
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
	makeVerbs   = map[string]bool{"create": true, "add": true, "enable": true, "connect": true, "activate": true, "apply": true}
)

func deletes(path string) bool {
	v := commandVerbs(path)
	return deleteVerbs[v[0]] || v[len(v)-1] == "delete"
}

func takesAway(path string) bool {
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

// rulesOut reports whether the request says not to do what the command does.
func (r statedRequest) rulesOut(path string) bool {
	return r.spares && r.opens != actionDelete && deletes(path)
}

// asksFor reports whether the request plainly asks for what the command does,
// which only one that takes something away needs.
func (r statedRequest) asksFor(path string) bool {
	return !takesAway(path) || r.takes && !r.both && !r.rulesOut(path)
}

// actionDepth is how far down the ranking a better first result is looked
// for, when the request does not rule the first one out.
const actionDepth = 10

// unaskedLead is the lead a command that takes something away needs when the
// request says nothing about that.
const unaskedLead = 1.5

// keepActionInCharge moves another command first when the first one does the
// opposite of what the request says to do.
func keepActionInCharge(ranked []tableScore, said statedRequest) {
	if len(ranked) < 2 {
		return
	}
	first := ranked[0].command
	var fits func(path string) bool
	limit := 0.0 // the least score to lift
	depth := len(ranked)
	switch {
	case said.opens == actionMake && !said.takes && takesAway(first):
		fits = func(p string) bool { return !takesAway(p) }
	case said.rulesOut(first):
		fits = func(p string) bool { return !deletes(p) }
	case (said.opens == actionDelete || said.opens == actionStop) && makes(first, said.opens == actionStop):
		beside := first[:strings.LastIndexByte(first, ' ')+1]
		fits = func(p string) bool { return takesAway(p) && !said.rulesOut(p) && strings.HasPrefix(p, beside) }
		depth = actionDepth
	case !said.takes && takesAway(first):
		fits = func(p string) bool { return !takesAway(p) }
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
