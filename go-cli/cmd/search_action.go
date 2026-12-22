package cmd

import "strings"

// Commands that do opposite things to one thing (create and delete, connect
// and disconnect) share nearly every word, and a learned table knows them
// only by the few they don't. A wrong delete is the worst answer search could
// give, so the action a request states is checked after the ranking:
//
//   - it opens with "add", "connect", "turn on"...: no command that takes
//     something away comes first;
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

var negations = map[string]bool{"don": true, "dont": true, "not": true, "never": true, "without": true, "instead": true, "rather": true, "no": true}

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

func negatedAt(tokens []string, i int) bool {
	for j := max(0, i-3); j < i; j++ {
		if negations[tokens[j]] && (j > 0 || tokens[j] != "no") {
			return true
		}
	}
	return false
}

// statedActions reads a request: the action it opens with, whether it says
// anywhere to delete or stop something, and whether it says not to delete.
func statedActions(tokens []string) (opens requestAction, takes, spares bool) {
	opened := false
	for i, t := range tokens {
		a := actionAt(tokens, i)
		if !opened && !searchStopwordSet[t] && !openers[t] {
			opened = true
			if !negatedAt(tokens, i) {
				opens = a
			}
		}
		switch {
		case a != actionDelete && a != actionStop:
		case !negatedAt(tokens, i):
			takes = true
		case a == actionDelete:
			spares = true
		}
	}
	return opens, takes, spares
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

// actionDepth is how far down the ranking a better first result is looked
// for.
const actionDepth = 10

// unaskedLead is the lead a command that takes something away needs when the
// request says nothing about that.
const unaskedLead = 1.5

// keepActionInCharge moves another command first when the first one does the
// opposite of what the request says to do.
func keepActionInCharge(ranked []tableScore, tokens []string) {
	if len(ranked) < 2 {
		return
	}
	opens, takes, spares := statedActions(tokens)
	first := ranked[0].command
	var fits func(path string) bool
	limit := 0.0 // the least score to lift
	switch {
	case opens == actionMake && !takes && takesAway(first):
		fits = func(p string) bool { return !takesAway(p) }
	case spares && opens != actionDelete && deletes(first):
		fits = func(p string) bool { return !deletes(p) }
	case (opens == actionDelete || opens == actionStop) && makes(first, opens == actionStop):
		beside := first[:strings.LastIndexByte(first, ' ')+1]
		fits = func(p string) bool { return takesAway(p) && strings.HasPrefix(p, beside) }
	case !takes && takesAway(first):
		fits = func(p string) bool { return !takesAway(p) }
		limit = ranked[0].score - unaskedLead
	default:
		return
	}
	for i := 1; i < len(ranked) && i < actionDepth; i++ {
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
