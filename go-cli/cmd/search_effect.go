package cmd

import (
	"fmt"
	"math"
	"net/netip"
	"regexp"
	"slices"
	"sort"
	"strings"
)

// How `p202 search` uses what a command does (command_effects.go):
//
//   - a destructive command ranks below every candidate that destroys
//     nothing, unless the request names its act ("merge", "delete");
//   - a request that asks to read ("show", "which", "read") ranks the reads
//     as a list of their own, first; the commands that change data follow;
//   - a request of several tasks is also answered part by part (steps).
//
// The request's verb is read from a word list, not understood: a request
// with no verb the lists know is "unstated" and keeps the learned order,
// destructive commands last.

type searchIntent string

const (
	intentRead     searchIntent = "read"
	intentChange   searchIntent = "change"
	intentUnstated searchIntent = "unstated"
)

func stemSet(words string) map[string]bool {
	out := map[string]bool{}
	for _, w := range strings.Fields(words) {
		out[stemWord(w)] = true
	}
	return out
}

var (
	// intentFillers come before the verb and decide nothing. After a
	// subject the sentence states something ("we track customers in LTV")
	// unless a word of asking follows ("I want to", "can you").
	intentFillers  = stemSet("m a an the my our this that these those some all every each so now first")
	intentSubjects = stemSet("i we you they")
	intentAsking   = stemSet("please kindly can could would will should must want need like to let us help me just d ll")
	// questionWords open a question, which is a read; questionAux only as
	// the request's first word ("is the kill switch on").
	questionWords = stemSet("what which who whose why when where whether how")
	questionAux   = stemSet("is are does do did has have was were am any")
	// "how do I delete", "where can I add", "what command merges", "a way
	// to": the verb after says what is asked.
	metaAfterHow = stemSet("to do does can could should would will did")

	// A verb also used as a noun ("the customer list", "an engagement
	// record") says what is asked only as a sentence's first word. Verbs that
	// ask for a thing whether or not it exists yet (get, give me, export,
	// report) are in neither list: "give me its tracking link" may need one
	// made.
	readVerbs        = stemSet("show display read see tell inspect identify compare explain summarize summarise describe diagnose analyze analyse investigate verify validate calculate compute predict lookup")
	readVerbsFirst   = stemSet("list check view review look find search watch monitor download print query preview audit trace measure estimate forecast size rank sort group break")
	changeVerbs      = stemSet("create add make delete remove erase merge rotate revoke archive discard undo revert restore rollback apply enable disable pause resume activate deactivate publish connect disconnect uninstall register assign rename replace clone duplicate reset clear attach configure edit modify grant approve cancel simulate resend retry refit backfill wipe purge destroy regenerate insert define combine dedupe")
	changeVerbsFirst = stemSet("record change update set import upload copy link sync run mark schedule install move tag post push track cap limit block point issue store split fix repair use start stop switch turn hold release send save new build setup put write submit kill launch load")
)

// requestIntent reads what a request asks for from its verb, which it also
// returns: the first word, fillers aside, of the first sentence that opens
// with a verb or a question. Failing that, a verb that is never a noun in
// the request's first clause. A part of a request with no verb of its own
// keeps the request's (inherit).
//
// Only a sentence's opening is read: "Import the file, and tell me what was
// new" is a change, though "tell" is a read's verb.
func requestIntent(query string, inherit searchIntent) (searchIntent, string) {
	sentences := sentenceEnd.Split(query, -1)
	for _, s := range sentences {
		if intent, verb := openingVerb(searchTokens(s)); intent != "" {
			return intent, verb
		}
	}
	for _, t := range searchTokens(stepSeparator.Split(sentences[0], 2)[0]) {
		switch {
		case readVerbs[t]:
			return intentRead, t
		case changeVerbs[t]:
			return intentChange, t
		}
	}
	return inherit, ""
}

var sentenceEnd = regexp.MustCompile(`[.?!]\s+`)

// openingVerb is the intent a sentence opens with, and its verb; "" when its
// first word, fillers aside, is neither a verb the lists know nor a question.
func openingVerb(toks []string) (searchIntent, string) {
	start := 0
	for i, t := range toks {
		next := ""
		if i+1 < len(toks) {
			next = toks[i+1]
		}
		if ((t == "how" || t == "where") && metaAfterHow[next]) || (t == "way" && next == "to") || (t == "command" && i < 5) {
			start = i + 1
			break
		}
	}
	subject, asking := false, false
	for i := start; i < len(toks); i++ {
		t := toks[i]
		if start == 0 && (questionWords[t] || (i == 0 && questionAux[t])) {
			return intentRead, ""
		}
		subject, asking = subject || intentSubjects[t], asking || intentAsking[t]
		if intentFillers[t] || intentSubjects[t] || intentAsking[t] || questionWords[t] || questionAux[t] {
			continue
		}
		if subject && !asking && start == 0 {
			return "", ""
		}
		next := ""
		if i+1 < len(toks) {
			next = toks[i+1]
		}
		switch {
		case t == "set up":
			return intentChange, "create"
		case t == "get" && next == "rid":
			return intentChange, "rid"
		case readVerbs[t] || readVerbsFirst[t]:
			return intentRead, t
		case changeVerbs[t] || changeVerbsFirst[t]:
			return intentChange, t
		}
		return "", ""
	}
	return "", ""
}

// destructiveActs are the words of a destructive command's name that say
// what it does, each with its kind of act. TestEveryCommandHasAnEffect
// holds every destructive command to having one.
var destructiveActs = map[string]string{
	"delete": "delete", "remove": "delete", "erase": "delete", "clear": "delete", "reset": "delete",
	"merge": "merge", "rotate": "rotate", "revoke": "revoke", "archive": "archive", "discard": "discard",
	"uninstall": "uninstall", "undo": "undo", "apply": "apply", "close": "close", "set": "set", "deactivate": "deactivate", "dismiss": "dismiss",
}

// destructiveActsAlso are acts a command's name does not say.
var destructiveActsAlso = map[string][]string{
	"p202 goal delete":            {"archive"},
	"p202 conversion undo-upload": {"delete"}, // it deletes the upload's conversions
	"p202 system retention set":   {"delete"}, // it sets what is deleted
	"p202 audit retention set":    {"delete"},
}

// actWords are the words of a request that ask for each kind of act.
var actWords = map[string]map[string]bool{
	"delete":     stemSet("delete remove erase clear reset wipe purge destroy rid drop trash forget deletion removal erasure"),
	"merge":      stemSet("merge combine consolidate dedupe deduplicate"),
	"rotate":     stemSet("rotate roll regenerate reissue renew replace rotation change reset"),
	"revoke":     stemSet("revoke"),
	"deactivate": stemSet("deactivate disable stop off"),
	"dismiss":    stemSet("dismiss decline reject refuse ignore turn"),
	"archive":    stemSet("archive retire"),
	"discard":    stemSet("discard cancel reject"),
	"uninstall":  stemSet("uninstall remove"),
	"undo":       stemSet("undo revert rollback restore reverse"),
	"apply":      stemSet("apply approve"),
	"close":      stemSet("close dismiss"),
	"set":        stemSet("set replace change update edit modify configure"),
}

// actsOf are the kinds of act a destructive command performs.
func actsOf(path string) []string {
	words := strings.Fields(path)
	var out []string
	for _, w := range strings.Split(words[len(words)-1], "-") {
		if act, ok := destructiveActs[w]; ok && !containsString(out, act) {
			out = append(out, act)
		}
	}
	return append(out, destructiveActsAlso[path]...)
}

// actsNamedIn are the kinds of destructive act a request asks for, in its
// own words as written.
func actsNamedIn(query string) map[string]bool {
	out := map[string]bool{}
	for _, t := range searchTokens(query) {
		for act, words := range actWords {
			if words[t] {
				out[act] = true
			}
		}
	}
	return out
}

func namesItsAct(path string, named map[string]bool) bool {
	for _, act := range actsOf(path) {
		if named[act] {
			return true
		}
	}
	return false
}

// searchAsk is what a request says beyond its words: what it asks for, the
// verb that says so, the destructive acts it names, and for a part that
// points back ("then apply it") the command group the part before it found.
type searchAsk struct {
	requestsCheck bool
	intent        searchIntent
	verb          string
	acts          map[string]bool
	group         string
	single        bool
	words         map[string]bool
}

func askOf(query string, inherit searchIntent) searchAsk {
	intent, verb := requestIntent(query, inherit)
	// A question may be followed by a separate instruction. Distinguish
	// "check it" from "the last check" by the sentence's opening verb.
	requestsCheck := false
	for _, sentence := range sentenceEnd.Split(query, -1) {
		_, op := openingVerb(searchTokens(sentence))
		if op == "check" || op == "verify" || op == "validate" {
			requestsCheck = true
			break
		}
	}
	// Keep real actions after a rename, but do not treat verbs inside
	// the replacement name as a request to perform them.
	if verb == "rename" {
		if names := quotedNames(query); len(names) > 0 {
			var actions strings.Builder
			start := 0
			for _, name := range names {
				actions.WriteString(query[start:name[0]])
				actions.WriteByte(' ')
				start = name[1]
			}
			actions.WriteString(query[start:])
			query = actions.String()
		}
	}
	words := termSetOf(searchTokens(query))
	acts := actsNamedIn(query)
	if words["take"] && words["away"] {
		acts["delete"] = true
	}
	return searchAsk{requestsCheck: requestsCheck, intent: intent, verb: verb, words: words, acts: acts, single: !stepSeparator.MatchString(query)}
}

// A campaign check inspects offer destinations, not the postback or
// tracker link mentioned in related help. Match the full noun phrase.
func urlCheckTarget(query string) string {
	var subject []string
	for _, w := range subjectWords(query) {
		switch w {
		case "check", "validate", "verify", "my", "our", "the", "please", "kindly":
		default:
			subject = append(subject, stemWord(w))
		}
	}
	switch strings.Join(subject, " ") {
	case "campaign url", "campaign offer url", "offer url":
		return "p202 campaign check-urls"
	case "tracking link", "tracker link", "tracking url", "tracker url":
		return "p202 tracker check-links"
	case "postback url", "conversion postback url", "postback link", "conversion postback link":
		return "p202 conversion postback-url"
	}
	return ""
}

// readsFor reports whether a command line belongs with the reads of a
// request: it only reads or only previews (--dry-run), or it is the write
// the request's own verb names (`p202 ad-connection check` re-reads the
// account and stores what it found).
func (a searchAsk) readsFor(path, line string) bool {
	if previews(line) {
		return true
	}
	switch effectOfLine(path, line) {
	case effectRead:
		return true
	case effectWrite:
		// A lookup can initialize missing data. Rank it as an answer to
		// a lookup request while still advertising its possible write.
		if initializesOnLookup(path) {
			// A request for prior results never authorizes a fresh setup
			// operation, even if its label occurs verbatim in the question.
			if a.words["history"] || a.words["result"] || a.words["log"] {
				return false
			}
			switch path {
			case "p202 landing-page check":
				return a.requestsCheck && (a.words["page"] || a.words["lp"])
			case "p202 landing-page code":
				return (a.words["page"] || a.words["lp"]) && (a.words["code"] || a.words["script"])
			case "p202 landing-page get", "p202 landing-page list":
				return (a.words["page"] || a.words["lp"]) && !a.words["check"] && !a.words["code"]
			case "p202 campaign get", "p202 campaign list", "p202 campaign overview":
				return a.words["campaign"] && !a.words["check"] && !a.words["url"] && !a.words["link"]
			case "p202 conversion postback-auth get":
				// The stored mode and readiness are available without
				// initializing anything. Only a value lookup needs get.
				return (a.words["token"] || a.words["secret"]) &&
					!a.words[stemWord("status")] && !a.words["readiness"] && !a.words["mode"]
			case "p202 conversion postback-url":
				return a.words["postback"] && (a.words["url"] || a.words["link"])
			case "p202 campaign templates":
				return a.words[stemWord("template")]
			case "p202 conversion pixel":
				return a.words["pixel"] || a.words["tag"]
			default:
				return false
			}
		}
		words := strings.Fields(path)
		return a.verb != "" && stemWord(strings.Split(words[len(words)-1], "-")[0]) == a.verb
	}
	return false
}

func commandGroup(path string) string {
	if words := strings.Fields(path); len(words) > 1 {
		return words[1]
	}
	return ""
}

// tier is where a candidate goes in a request's answer: 0 with the answers,
// 1 after them (a write, for a read request), 2 last (a destructive command
// the request does not name).
//
// A request that is a task's page or phrase word for word is that task's
// ("Get Links" makes a link, "webhook secret leaked" rotates the secret),
// except that a read request is never answered with a destructive command
// unless the line offered is its preview.
func (a searchAsk) tier(f effectCandidate, termSet map[string]bool) int {
	effect := effectOfLine(f.command, f.try)
	exact := namesAGroupExactly(f.doc, termSet)
	switch {
	case a.intent == intentRead && (a.readsFor(f.command, f.try) || (exact && effect == effectWrite)):
		return 0
	case a.intent == intentRead && effect == effectWrite:
		return 1
	case a.intent == intentRead:
		return 2
	case effect == effectDestructive && !previews(f.try) && !exact && !namesItsAct(f.command, a.acts):
		return 2
	}
	return 0
}

// lookupTopic picks the specific resource a read asks about when the
// general wording also describes another command. Keep the learned ranking
// for the alternatives, and leave requests with a named action alone.
func (a searchAsk) lookupTopic() string {
	w := a.words
	if a.intent != intentRead {
		return ""
	}
	switch {
	case a.requestsCheck && w["landing"] && w["page"] && !w["history"] && !w["result"] && !w["log"] && !w["url"]:
		return "p202 landing-page check"
	case w["postback"] && !w["saved"] && (w[stemWord("status")] || w["mode"] || w[stemWord("readiness")]) && (w["auth"] || w["authentication"] || w["token"]):
		return "p202 conversion postback-auth readiness"
	case (w["tracker"] || w["tracking"]) && (w["link"] || w["url"]) && !w["postback"] && !a.requestsCheck:
		switch {
		case w["work"] || w["working"] || w["broken"] || w["valid"]:
			return "p202 tracker check-links"
		case w["all"] || w["multiple"] || w["several"]:
			return "p202 tracker bulk-urls"
		case a.verb == "show" || a.verb == "display" || a.verb == "get" || a.verb == "read":
			return "p202 tracker get-url"
		}
	case w["customer"] && w["profile"]:
		return "p202 ltv customers"
	case w["engagement"] && (w["ltv"] || w["customer"] || a.group == "ltv"):
		return "p202 ltv engagement"
	}
	return ""
}

// A customer erasure request can describe the personal information to
// remove in prose. Keep the command discoverable without treating that
// description as an executable order or an instruction about a subresource.
func (a searchAsk) customerErasure() bool {
	w := a.words
	return a.intent == intentChange && a.verb == "erase" && w["customer"] &&
		(w["gdpr"] || w[stemWord("personal")] || w[stemWord("everything")]) &&
		!w["alias"] && !w["field"] && !w["event"] && !w["product"] && !w["revenue"]
}

// A setup request can name the thing to install without the command's
// verb. Resolve only the setup concepts with a known operational meaning.
func (a searchAsk) setupTopic() (path, line string) {
	w := a.words
	if a.intent != intentChange || a.recordAction() || a.verb == "apply" || a.verb == "discard" {
		return "", ""
	}
	switch {
	case w["universal"] && (w["tag"] || w["pixel"]) && !w["postback"]:
		return "p202 conversion pixel", "p202 conversion pixel --type universal"
	case w["event"] && (w["funnel"] || (a.verb == "send" && w["named"])) && !w["goal"] && !w["forecast"]:
		return "p202 event send", ""
	case w["server"] && (w["confirmed"] || w["confirmation"]) && (w["lead"] || w["conversion"]):
		return "p202 conversion postback-url", ""
	}
	return "", ""
}

// effectCandidate keeps the learned score and the command line it would offer together.
type effectCandidate struct {
	tableScore
	try      string
	doc      *commandText
	tier     int
	coverage float64
}

// Keep the learned order within each effect tier.
func orderByEffect(ranked []tableScore, commands map[string]*commandInfo, shorts map[string]string, terms []string, ask searchAsk, said statedRequest) []effectCandidate {
	termSet := termSetOf(terms)
	out := make([]effectCandidate, 0, len(ranked))
	for _, score := range ranked {
		path := score.command
		if path == "p202 ltv customer alias remove" && !ask.words[stemWord("alias")] && !ask.words[stemWord("aliases")] && !ask.words[stemWord("identifier")] {
			continue
		}
		// Scoring touches the whole catalog. Only commands with a task or
		// effect-changing flags can change tier based on their suggested line.
		f := effectCandidate{tableScore: score}
		c := commands[path]
		if len(commandWritesWith[path]) > 0 || (len(c.Tasks) > 0 && (effectOf(path) == effectDestructive || ask.intent == intentRead && effectOf(path) == effectWrite)) {
			f.doc = &commandText{}
			taskFieldsOf(f.doc, c.Tasks)
			f.try = f.doc.taskLine(terms)
			if len(commandWritesWith[path]) > 0 {
				commandFields(f.doc, c, shorts)
				f.try = tryLine(path, f.try, f.doc.values, f.doc.slots, terms, termSet)
			}
		}
		f.tier = ask.tier(f, termSet)
		out = append(out, f)
	}
	sort.SliceStable(out, func(i, j int) bool {
		if ti, tj := out[i].tier, out[j].tier; ti != tj {
			return ti < tj
		}
		return ask.group != "" && commandGroup(out[i].command) == ask.group && commandGroup(out[j].command) != ask.group
	})
	// Within a matched command group prefer an explicitly named write
	// over a related operation whose help happens to mention the verb.
	if len(out) > 1 && ask.single && ask.intent == intentChange && termSet[ask.verb] && !namesAGroupExactly(commandTextOf(commands[out[0].command], shorts), termSet) {
		group := commandGroup(out[0].command)
		// Do not turn an already matched subgroup operation (for example
		// user apikey create) into an operation on its parent.
		specific := strings.HasSuffix(out[0].command, " "+ask.verb) && strings.Count(out[0].command, " ") > 2
		if termSet[group] && !specific {
			for i, candidate := range out {
				if candidate.command == "p202 "+group+" "+ask.verb && effectOf(candidate.command) == effectWrite && !said.rulesOut(candidate.command) {
					copy(out[1:i+1], out[:i])
					out[0] = candidate
					break
				}
			}
		}
	}
	return out
}

// searchStep is one part of a request of several tasks, with its own
// candidates.
type searchStep struct {
	Part         string         `json:"part"`
	Intent       searchIntent   `json:"intent"`
	GoodMatch    bool           `json:"good_match"`
	UnknownTerms []string       `json:"unknown_terms,omitempty"`
	NotInCLI     string         `json:"not_in_cli,omitempty"`
	Results      []searchResult `json:"results"`
}

const (
	stepResults = 3
	maxSteps    = 8
	stepsHint   = "This reads as %d tasks: `steps` has the commands for each part."
	doubtedHint = "A part that deletes, stops, replaces or spends is not sure (good_match false), since not every word of the request is understood: settle that before running it."
)

var stepSeparator = regexp.MustCompile(`(?i)\s*(?:[,;]|[.?!]\s|\b(?:and then|and also|and|then|plus|also|after that)\b)\s*`)

// A date range is one condition on a task. Recognize its shape without
// assigning dates: search must not pick just one endpoint as the period.
const (
	rangeMonth = `(?:jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|jun(?:e)?|jul(?:y)?|aug(?:ust)?|sep(?:t(?:ember)?)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?)`
	rangeDay   = `\d{1,2}(?:st|nd|rd|th)?`
	rangeDate  = `(?:\d{4}-\d{2}-\d{2}|today|yesterday|(?:mon|tues|wednes|thurs|fri|satur|sun)day|` +
		`(?:` + rangeMonth + `(?:\s+` + rangeDay + `)?|` + rangeDay + `\s+` + rangeMonth + `)(?:,?\s+\d{4})?)`
)

var taskDateRange = regexp.MustCompile(`(?i)\b(?:between|from)\s+` + rangeDate + `\s+(?:and|to|through)\s+` + rangeDate + `\b`)

// A range inside a quoted name stays together, but is not a filter.
// Look for a real range outside the name as well.
func hasReportRange(query string) bool {
	if !taskDateRange.MatchString(query) {
		return false
	}
	return taskDateRange.MatchString(calledName.ReplaceAllString(query, "id 0"))
}

// quotedNames returns only closed pairs. A separator or action verb in
// the name is data, while words after the closing quote can start a task.
func quotedNames(query string) [][]int {
	var windows [][]int
	var closeQuote rune
	var open int
	for i, r := range query {
		if i > 0 && query[i-1] == '\\' {
			continue
		}
		if closeQuote != 0 {
			if r != closeQuote {
				continue
			}
			// An apostrophe in a name such as O'Neill is not its end.
			next := i + len(string(r))
			if (r == '\'' || r == '’') && next < len(query) && !strings.ContainsRune(" \t\r\n,;:.?!)]}", rune(query[next])) {
				continue
			}
			windows = append(windows, []int{open, next})
			closeQuote = 0
			continue
		}
		switch r {
		case '"':
			closeQuote = '"'
		case '“':
			closeQuote = '”'
		case '‘':
			closeQuote = '’'
		case '\'':
			if i > 0 && !strings.ContainsRune(" \t\r\n:([{", rune(query[i-1])) {
				continue
			}
			closeQuote = '\''
		default:
			continue
		}
		open = i
	}
	return windows
}

// splitTaskClauses keeps commas and conjunctions inside date ranges.
// Use the original text for step names, including capitalization.
func splitTaskClauses(query string) []string {
	windows := taskDateRange.FindAllStringIndex(query, -1)
	windows = append(windows, quotedNames(query)...)
	if len(windows) == 0 {
		return stepSeparator.Split(query, -1)
	}
	slices.SortFunc(windows, func(a, b []int) int { return a[0] - b[0] })
	var parts []string
	start := 0
	for _, sep := range stepSeparator.FindAllStringIndex(query, -1) {
		for len(windows) > 0 && windows[0][1] <= sep[0] {
			windows = windows[1:]
		}
		if len(windows) > 0 && sep[0] >= windows[0][0] && sep[1] <= windows[0][1] {
			continue
		}
		parts = append(parts, query[start:sep[0]])
		start = sep[1]
	}
	return append(parts, query[start:])
}

// requestParts splits a request at its commas and conjunctions; a part with
// no word to search for is dropped.
func requestParts(query string) []string {
	var out []string
	for _, p := range splitTaskClauses(query) {
		p = strings.Trim(p, " \t\n.?!:")
		// A bare ID or ordinal after a comma or "and" extends the preceding
		// selection. It cannot be a separate task.
		selector := strings.TrimPrefix(strings.Join(subjectWords(p), " "), "the ")
		selector = strings.TrimSuffix(selector, " one")
		positions := positionWords(searchTokens(selector))
		// A shared noun can follow the last ordinal ("second and fourth
		// customers"). Only extend a prior position so independent reads
		// such as "list users and latest campaigns" stay separate.
		continuation := false
		if len(out) > 0 && len(positions) > 0 && selectionPosition(positions[0]) {
			prior := strings.Join(subjectWords(out[len(out)-1]), " ")
			previous := positionWords(searchTokens(strings.TrimSuffix(prior, " one")))
			// Compare the nouns independently of counts on either side.
			// Retain every quantity in the actual command for validation.
			noun := positions[1:]
			for len(noun) > 0 && selectionCount(noun[0]) {
				noun = noun[1:]
			}
			// A repeated noun lets a count alone identify a group ("two
			// users and the last user"). A trailing ID on an unrelated
			// record must not absorb a separate task.
			n := len(previous) - len(noun)
			shared := n > 0 && len(noun) > 0 && slices.Equal(previous[n:], noun)
			if !shared {
				n = len(previous)
			}
			counted := n > 0 && selectionCount(previous[n-1])
			for n > 0 && selectionCount(previous[n-1]) {
				n--
			}
			continuation = len(noun) == 0 || (shared && counted)
			if n > 0 {
				word := previous[n-1]
				continuation = continuation || selectionPosition(word) || word == "that" || word == stemWord("this")
			}
		}
		if len(out) > 0 && (recordID.MatchString(selector) || bareMalformedID(out[len(out)-1], p) || continuation) {
			out[len(out)-1] += " and " + p
			continue
		}
		if len(searchQueryTerms([]string{p})) > 0 {
			out = append(out, p)
		}
	}
	return out
}

func selectionCount(word string) bool {
	return !selectionPosition(word) && (quantityWords[word] || quantityDigits.MatchString(word))
}

func selectionPosition(word string) bool {
	return relativePositions[word] || ordinalWords[word] || ordinalDigits.MatchString(word)
}

var backPointers = stemSet("it its them their they one that those these")

// For an explicit target, a trailing "for each of them" describes the
// recipients. Keep it in the displayed step but rank the requested action.
func actionClause(part string) string {
	fields := strings.Fields(part)
	for i, f := range fields {
		if i < 2 || !strings.EqualFold(f, "for") {
			continue
		}
		prefix := strings.Join(fields[:i], " ")
		if pointsBack(prefix) || !pointsBack(strings.Join(fields[i+1:], " ")) {
			return part
		}
		// "create one for them" still needs its target from the prior read.
		if len(meaningfulTokens(prefix)) >= 2 {
			return prefix
		}
	}
	return part
}

// pointsBack reports whether a part names what the part before it did by a
// pronoun ("then apply it", "make a key for them").
func pointsBack(part string) bool {
	words := searchTokens(part)
	for i, t := range words {
		// "one named event" supplies a quantity and a new subject.
		// "one" and "one of them" refer to a previous step.
		if t == "one" && i+1 < len(words) && words[i+1] != "of" {
			continue
		}
		if backPointers[t] {
			return true
		}
	}
	return false
}

// These list commands name their resource in the plural. Their writes
// live under a separate, singular path.
var ltvListResources = map[string]string{
	"p202 ltv webhooks list":     "webhook",
	"p202 ltv fields list":       "field",
	"p202 ltv integrations list": "integration",
	"p202 ltv customers":         "customer",
	"p202 ltv companies":         "company",
	"p202 ltv products":          "product",
}

func directStep(tree commandTree, path string, matched []string) searchAnswer {
	for _, doc := range tree.Commands {
		if doc.Path == path {
			return searchAnswer{GoodMatch: true, Results: []searchResult{{
				Command: path, Short: doc.Short, Effect: effectOf(path),
				Matched: matched, Coverage: 1,
			}}}
		}
	}
	return searchAnswer{Results: []searchResult{}}
}

// These lookups can also repair public IDs. Their effect stays write,
// but they still establish the subject for the next step.
func resourceLookup(path string) bool {
	return effectOf(path) == effectRead || initializesOnLookup(path)
}

func initializesOnLookup(path string) bool {
	switch path {
	case "p202 campaign list", "p202 campaign get", "p202 campaign overview", "p202 landing-page list", "p202 landing-page get",
		"p202 landing-page check", "p202 landing-page code", "p202 conversion postback-auth get",
		"p202 conversion postback-url", "p202 conversion pixel", "p202 campaign templates":
		return true
	}
	return false
}

// Keep the parent group when spelling out a nested resource. Callers
// handle plural selections before normalizing a singular action target.
func resourceName(name string) string {
	if name == "user api key" {
		return "user apikey"
	}
	return name
}

// A broad group such as ltv covers several unrelated resources. Only a
// clear read of a particular resource can supply a later action's target.
func stepResource(step searchStep) string {
	if len(step.Results) == 0 || !resourceLookup(step.Results[0].Command) {
		return ""
	}
	path := step.Results[0].Command
	last := strings.LastIndexByte(path, ' ')
	resource := path[:last]
	if noun := ltvListResources[path]; noun != "" && path[last+1:] != "list" {
		resource += " " + noun
	} else {
		switch path[last+1:] {
		case "list", "get", "show":
		default:
			return ""
		}
	}
	// A customer alias or field is not the customer. Only carry an
	// unambiguous resource name into the next step.
	noun := resource[strings.LastIndexByte(resource, ' ')+1:]
	var subject []string
	for _, word := range searchTokens(step.Part) {
		if intentFillers[word] || intentAsking[word] || word == "list" || word == "get" || word == "show" || word == "read" {
			continue
		}
		subject = append(subject, word)
	}
	if !step.GoodMatch {
		return ""
	}
	name := strings.Join(subject, " ")
	full := strings.Join(searchTokens(strings.TrimPrefix(resource, "p202 ")), " ")
	if resourceName(name) == full || name == strings.Join(searchTokens(noun), " ") ||
		(resource == "p202 ltv customer" && name == "customer profile") ||
		(resource == "p202 change" && name == "staged change") {
		return resource
	}
	return ""
}

var quantityWords = stemSet("both most everything last next top bottom few several remaining rest half dozen zero two three four five six seven eight nine ten eleven twelve thirteen fourteen fifteen sixteen seventeen eighteen nineteen twenty thirty forty fifty sixty seventy eighty ninety hundred thousand million")
var ordinalWords = stemSet("first second third fourth fifth sixth seventh eighth ninth tenth eleventh twelfth thirteenth fourteenth fifteenth sixteenth seventeenth eighteenth nineteenth twentieth thirtieth fortieth fiftieth sixtieth seventieth eightieth ninetieth hundredth thousandth millionth")
var relativePositions = stemSet("last next previous final latest earliest newest oldest recent")
var ordinalDigits = regexp.MustCompile("^[0-9]+(st|nd|rd|th)$")
var quantityDigits = regexp.MustCompile("^[0-9]+(st|nd|rd|th)?$")

// "Most recent" selects a position. "Most" on its own quantifies a group.
func positionWords(words []string) []string {
	out := words[:0]
	for i, word := range words {
		if word == "most" && i+1 < len(words) && words[i+1] == "recent" {
			continue
		}
		out = append(out, word)
	}
	return out
}

// Match an entire change ID before tokenization splits the underscore.
var stagedLookupID = regexp.MustCompile(`(?i)\bchange(?:\s+(?:(?:with|by)\s+)?id)?\s+chg_[0-9a-f]{24}[.!?]*$`)

// Drop only the suffix that selects one record. Keep quantities, nouns
// and other identifiers so ambiguous requests still require a selection.
func lookupWords(clause string) ([]string, bool) {
	if loc := stagedLookupID.FindStringIndex(clause); loc != nil {
		return subjectWords(clause[:loc[0]] + "change"), true
	}
	words := subjectWords(clause)
	subject := withoutRecordID(words)
	if len(subject) == len(words) {
		return words, false
	}
	if n := len(subject); n > 1 && subject[n-1] == "id" {
		subject = subject[:n-1]
		if subject[n-2] == "with" || subject[n-2] == "by" {
			subject = subject[:n-2]
		}
	}
	return subject, true
}

// "Get Links" may create a link. Count an initial get as a lookup
// only for a named resource with a single explicit identifier.
func explicitGet(part string) bool {
	words, identified := lookupWords(part)
	if !identified {
		return false
	}
	for len(words) > 0 && (intentAsking[words[0]] || intentFillers[words[0]]) {
		words = words[1:]
	}
	if len(words) < 2 || words[0] != "get" {
		return false
	}
	lookup := askOf(part, intentRead)
	lookup.intent, lookup.verb = intentRead, "get"
	path, ok := scopedFollowUp("", part, lookup)
	return ok && path != ""
}

var recordID = regexp.MustCompile("^[1-9][0-9]*$")

// Keep signs and punctuation until the request has established what the
// number means. A payout of 0.25 is ordinary, a campaign ID of 0.25 is not.
var malformedID = regexp.MustCompile(`^(?:[-+−][0-9]+|0[0-9]*|[-+−]?(?:\.[0-9]+|[0-9]+(?:[./-][0-9]+)+))$`)

// Keep "7 and 0.5 with no clicks" together so the first ID cannot be
// acted on alone. In a read, a date can start a separate report, as in
// "show campaign 4 and 2026-12-01 clicks". Keep paired dates together.
func bareMalformedID(previous, part string) bool {
	words := strings.Fields(part)
	// "Update user 7, ID 12/1" is one invalid selection. Splitting
	// off the ID label would offer an update for the first ID alone.
	if len(words) > 1 && idWords[stemWord(strings.ToLower(strings.TrimSuffix(words[0], ":")))] {
		return malformedID.MatchString(strings.TrimPrefix(words[1], "#")) || clockTime.MatchString(words[1])
	}
	if len(words) == 0 || !malformedID.MatchString(strings.TrimPrefix(words[0], "#")) && !clockTime.MatchString(words[0]) {
		return false
	}
	if !datedReport(words) {
		return true
	}
	before := strings.Fields(previous)
	last := before[len(before)-1]
	if selectionDate.MatchString(last) || shortDate.MatchString(last) {
		return true
	}
	intent, _ := requestIntent(previous, intentUnstated)
	return intent != intentRead || statedActions(requestWords(previous)).takes
}

// The last noun before a record number can be plural or part of a longer
// name ("landing pages"). Include ID labels and aliases used in requests.
var recordNouns = func() map[string]bool {
	nouns := stemSet("id number entry rule record offer category member link key")
	for path := range commandEffects {
		i := strings.LastIndexByte(path, ' ')
		switch path[i+1:] {
		case "get", "show", "delete", "update", "erase", "remove":
			words := rawWords(path[:i])
			nouns[stemWord(words[len(words)-1])] = true
		}
	}
	return nouns
}()

var (
	// Keep list boundaries and explicit ID markers in the same token stream
	// as the numbers. Fields handles ordinary and non-breaking spaces alike.
	selectionPunctuation = strings.NewReplacer(",", " and ", "&", " and ", "#", " id ", ";", " then ", ":", " : ", "=", " : ")
	selectionDate        = regexp.MustCompile(`^[0-9]{4}-(?:0[1-9]|1[0-2])(?:-(?:0[1-9]|[12][0-9]|3[01]))?$`)
	// Local date spellings only count in a reporting or event context.
	// Recognizing the period here never chooses a day/month convention.
	shortDate = regexp.MustCompile(`^(?:[0-9]{1,2}/[0-9]{1,2}(?:/[0-9]{2,4}|-[0-9]{1,2}/[0-9]{1,2})?|` +
		`[0-9]{4}[-./](?:0?[1-9]|1[0-2])[-./](?:0?[1-9]|[12][0-9]|3[01])|` +
		`[0-9]{1,2}[-.][0-9]{1,2}[-.][0-9]{4}|(?:0?[1-9]|1[0-2])-(?:0?[1-9]|[12][0-9]|3[01]))$`)
	clockTime       = regexp.MustCompile(`^(?:[01]?[0-9]|2[0-3]):[0-5][0-9]$`)
	dottedDay       = regexp.MustCompile(`^(?:0[1-9]|[12][0-9]|3[01])\.(?:0[1-9]|1[0-2])$`)
	selectionAmount = regexp.MustCompile(`^(?:0|[0-9]*\.[0-9]+)$`)
	creationVerbs   = wordSet("record create add log send new")
	valueVerbs      = wordSet("set update change edit modify")
	amountFields    = wordSet("amount value payout cost cpc cpa cpm price bid budget rate revenue refund spend fee commission")
	saleNouns       = wordSet("conversion event lead purchase refund revenue sale")
	ownerLinks      = wordSet("for on of to from by under in with")
	reportSubjects  = stemSet("report summary timeseries breakdown stats statistics performance profit revenue spend cost clicks conversions sales traffic roi")
)

// A date or range immediately before a reporting subject is a period.
// A later qualifying phrase like "with no clicks" is not enough.
func datedReport(words []string) bool {
	if len(words) < 2 || !selectionDate.MatchString(words[0]) && !shortDate.MatchString(words[0]) {
		return false
	}
	if len(words) >= 4 && (words[1] == "and" || words[1] == "to" || words[1] == "through") &&
		(shortDate.MatchString(words[2]) || selectionDate.MatchString(words[2])) {
		words = words[2:]
	}
	return reportSubjects[stemWord(strings.ToLower(strings.TrimRight(words[1], ".!?")))]
}

// A grouping ("profit by campaign"), a filter ("clicks for tracker 4")
// or a following report noun ("campaign 12/1 report") gives the date a
// role beyond identifying the record. "Show campaign 12/1" lacks one.
func reportDateContext(tokens []string, i int, haveID bool) bool {
	for j, w := range tokens[:i] {
		if w == "by" || w == "per" || haveID && w == "numbers" || haveID && ownerLinks[w] &&
			(j > 1 || j == 1 && reportSubjects[stemWord(tokens[0])]) {
			return true
		}
	}
	return datedReport(tokens[i:])
}

// A date after a selected record is the period of a report or the date
// of an event. Require a request that uses a date before accepting it as
// part of a change. A list of IDs or a date in the ID slot is different.
func recordPeriod(prefix []string, verb string) bool {
	switch {
	case creationVerbs[verb], verb == "refund":
		return slices.ContainsFunc(prefix, func(w string) bool {
			return saleNouns[stemWord(w)] || w == "report" || w == "spend" || w == "cost"
		})
	case verb == "schedule":
		return slices.Contains(prefix, "report")
	case verb == "backfill":
		return slices.Contains(prefix, "clicks")
	case verb == "resend":
		return slices.Contains(prefix, "postbacks")
	case valueVerbs[verb], verb == "import", verb == "upload":
		return slices.ContainsFunc(prefix, func(w string) bool { return amountFields[stemWord(w)] })
	case verb == "reevaluate":
		return slices.Contains(prefix, "goal")
	case verb == "analyze", verb == "analyse", verb == "forecast", verb == "compare", verb == "report", verb == "export":
		return true
	}
	return false
}

// An amount can precede an owner ("record 12.50 for click 5") or follow
// an ID ("set tracker 5 0.25 cpc"). Explicit IDs and lists still require
// whole positive numbers. Short dates filter collections, not single IDs.
func selectionValue(part, word, subject, verb string, creating, haveID, reporting bool) bool {
	noun := stemWord(subject)
	if !haveID && idWords[noun] {
		return false
	}
	isDate := selectionDate.MatchString(word)
	if creating && !haveID && saleNouns[noun] && shortDate.MatchString(word) {
		return true
	}
	if selectionAmount.MatchString(word) || isDate {
		words := rawWords(part)
		sale := creationVerbs[verb] && slices.ContainsFunc(words, func(w string) bool { return saleNouns[w] })
		if creating && !haveID {
			return true
		}
		if !isDate {
			// A bare second number, even after a valid ID, does not say
			// what to update. Require an amount field or a sale.
			return haveID && (sale || valueVerbs[verb] && slices.ContainsFunc(words, func(w string) bool { return amountFields[w] }))
		}
	}
	// "Clicks 2026-12" needs no opening verb. A request to change a
	// record still needs its ID, even when the number resembles a date.
	if isDate || reporting || !haveID && subject != noun && shortDate.MatchString(word) {
		intent, _ := requestIntent(part, intentUnstated)
		return intent != intentChange && !statedActions(requestWords(part)).takes
	}
	return false
}

// A colon normally separates an ID or field from its value. Keep
// clock times intact so neither half can turn into a record number.
func selectionTokens(part string) []string {
	if !strings.Contains(part, ":") {
		return strings.Fields(selectionPunctuation.Replace(part))
	}
	var tokens []string
	for _, word := range strings.Fields(part) {
		if clockTime.MatchString(strings.TrimRight(word, ".!?")) {
			tokens = append(tokens, word)
		} else {
			tokens = append(tokens, strings.Fields(selectionPunctuation.Replace(word))...)
		}
	}
	return tokens
}

func invalidRecordSelection(part string) bool {
	if !strings.ContainsAny(part, "0-+−./:") {
		return false
	}
	// A quoted name is not a sequence of record selections.
	part = calledName.ReplaceAllString(part, "name")
	tokens := selectionTokens(strings.ToLower(part))
	verb := firstVerb(tokens)
	creating := creationVerbs[verb]
	subject, haveID, idList := "", false, false
	for i, token := range tokens {
		noun := stemWord(subject)
		word := strings.TrimRight(token, ".!?")
		if word == ":" {
			continue
		}
		if ownerLinks[word] {
			creating = false
		}
		if recordNouns[noun] {
			if (noun == "filter" || noun == "entry") && word == "for" {
				continue
			}
			// "Campaign 4 numbers" asks for metrics. "Campaign number 4"
			// still introduces an explicit ID.
			if word == "numbers" && haveID && !idList {
				continue
			}
			if malformedID.MatchString(word) || clockTime.MatchString(word) {
				// "Add user 3 to role 4" relates existing records. In "add
				// conversion 12.50 to click 4" the amount is part of the sale.
				assigning := !haveID && verb == "add" && !saleNouns[noun] && slices.Contains(tokens[i+1:], "to")
				short := shortDate.MatchString(word)
				reporting := short && reportDateContext(tokens, i, haveID)
				// A comma before a period ("campaign 4, 12/1") is not
				// a request to select another ID. Preserve list checks
				// for amounts and other malformed record numbers.
				period := haveID && (short || selectionDate.MatchString(word))
				dated := period && recordPeriod(tokens[:i], verb)
				// "01.12" could be an amount. Only give it the same role
				// as a time in a read with an identified report filter.
				if haveID && (dottedDay.MatchString(word) || clockTime.MatchString(word)) && reportDateContext(tokens, i, haveID) {
					intent, _ := requestIntent(part, intentUnstated)
					dated = intent != intentChange && !statedActions(requestWords(part)).takes
				}
				if dated || (!idList || period) && !assigning && selectionValue(part, word, subject, verb, creating, haveID, reporting) {
					subject, haveID, creating = "", false, false
					continue
				}
				if noun == "click" || noun == "filter" || noun == "entry" {
					if _, err := netip.ParseAddr(word); err == nil {
						continue
					}
				}
				return !saysNotToDo(requestWords(part))
			}
			// A second ID can follow a comma, "and", or both.
			if recordID.MatchString(word) {
				haveID, idList = true, idList || haveID
				continue
			}
			if haveID && (word == "and" || word == "or") {
				idList = true
				continue
			}
			// "update tracker 4 campaign: 0" sets a field of tracker 4.
			// Keep "tracker ID: 0" and "tracker: 0" in the ID position.
			if haveID && !idList && valueVerbs[verb] && !idWords[stemWord(word)] && i+1 < len(tokens) && tokens[i+1] == ":" {
				subject, haveID = "", false
				continue
			}
		}
		subject = word[strings.LastIndexByte(word, '-')+1:]
		haveID, idList = false, valueVerbs[verb] && subject != stemWord(subject)
	}
	return false
}

// A trailing numeric ID names a record. A leading number is a quantity.
func withoutRecordID(subject []string) []string {
	if n := len(subject); n > 1 && recordID.MatchString(subject[n-1]) {
		prev := subject[n-2]
		if !ordinalWords[prev] && !relativePositions[prev] && !quantityWords[prev] && !backPointers[prev] && !intentFillers[prev] && !quantityDigits.MatchString(prev) {
			return subject[:n-1]
		}
	}
	return subject
}

func (a searchAsk) deletion() bool {
	return a.intent == intentChange && (a.verb == "delete" || a.verb == "remove" || a.verb == "erase")
}

// Record updates and deletions share the same ID and quantity rules.
func (a searchAsk) recordAction() bool {
	return a.deletion() || (a.intent == intentChange && a.verb == "update")
}

// A polite suffix does not change the number of records or hide a trailing ID.
// Keep quantities and positions, even if they are filler for ranking.
func subjectWords(clause string) []string {
	return withoutPoliteSuffix(rawWords(clause))
}

func withoutPoliteSuffix(words []string) []string {
	for len(words) > 0 {
		n := len(words)
		if n >= 2 && words[n-2] == "for" && (words[n-1] == "me" || words[n-1] == "us") {
			words = words[:n-2]
			continue
		}
		switch words[n-1] {
		case "please", "kindly", "now", "thanks":
			words = words[:n-1]
		default:
			return words
		}
	}
	return words
}

// Steps and MCP may use a known command only when the request supplies
// a supported selection. An unresolved selection still blocks re-ranking.
func namedRecordAction(tree commandTree, clause string, ask searchAsk, standalone bool) (string, bool) {
	path, selected := recordActionCandidate(tree, clause, ask, standalone)
	if !selected {
		return "", path != ""
	}
	return path, true
}

// recordActionCandidate distinguishes identifying a command from selecting
// records it can act on. Only standalone discovery can show the former alone.
func recordActionCandidate(tree commandTree, clause string, ask searchAsk, standalone bool) (string, bool) {
	if path := singleActionTarget("", clause, ask); path != "" {
		return path, true
	}
	// Structured quantities and ID lists do not become a single record
	// merely because the ranker knows the resource. Leave longer task
	// descriptions ("erase everything we hold about a customer") to ranking.
	words := subjectWords(clause)
	if path := fieldUpdate(tree, words, ask); path != "" {
		return path, singleFieldValue(clause)
	}
	if path := relatedAction(words, ask); path != "" {
		return path, false
	}
	// Keep demonstratives scoped to the prior selection. Stripping
	// "that" as filler would change a reference into a new subject.
	if !standalone && (slices.Contains(words, "that") || slices.Contains(words, "this")) {
		return "", false
	}
	// Keep filters and parent IDs out of command discovery. In "delete
	// clicks for campaign 7", campaign 7 narrows the clicks, and can
	// never become the target of the deletion.
	var parent []string
filters:
	for i, w := range words {
		switch w {
		case "by", "with":
			if i+1 < len(words) && (words[i+1] == "id" || words[i+1] == "ids") {
				continue
			}
		case "of":
			// In "both of the customers", the noun after "of" is the
			// subject. In "webhooks of customer 3" it is a parent.
			if i < 2 || quantityWords[words[i-1]] || selectionPosition(words[i-1]) ||
				(quantityDigits.MatchString(words[i-1]) && (i == 2 || selectionPosition(words[i-2]))) ||
				words[i-1] == "all" || words[i-1] == "any" || words[i-1] == "one" ||
				words[i-1] == "each" || words[i-1] == "some" {
				continue
			}
			fallthrough
		case "for", "from", "in", "on", "under", "where", "whose", "before", "after", "since", "within", "not":
			// "Erase all data for customer 12" names the customer here.
			if i > 0 && words[i-1] == "data" && ask.verb == "erase" {
				continue
			}
		default:
			continue
		}
		if i > 1 {
			words, parent = words[:i], words[i+1:]
			break filters
		}
	}
	qualified := parent != nil
	ids := 0
	for len(words) > 0 {
		tail := words[len(words)-1]
		if recordID.MatchString(tail) {
			ids++
		} else if tail != "and" && tail != "id" && tail != "ids" && tail != "by" && tail != "with" {
			break
		}
		words = words[:len(words)-1]
	}
	if n := len(words); n > 0 && (qualified || ids > 0 || stemWord(words[n-1]) != words[n-1] || slices.Contains(words, "and")) {
		child := stemWord(words[n-1])
		words[n-1] = child
		if qualified {
			if path := childAction(child, parent, ask); path != "" {
				return path, false
			}
		}
		// Explicit resource names can select a bulk command only when
		// the CLI itself advertises an ID list. Never infer a bulk target
		// from a pronoun, an ordinal or a different resource's description.
		// A bare plural can discover a command on its own. In a sequence,
		// require IDs or an explicit selection before acting on a list.
		if path := singleActionTarget("", strings.Join(words, " "), ask); path != "" && !qualified && (standalone || ids > 0) {
			for _, doc := range tree.Commands {
				if doc.Path != path {
					continue
				}
				for _, flag := range doc.Flags {
					if flag.Name == "ids" {
						return path, true
					}
				}
			}
		}
		// A qualifier may prevent selecting a record without obscuring the
		// command. Prefer the full noun, e.g. "user role" over "role".
		for i := max(0, n-4); i < n; i++ {
			if path := singleActionTarget("", strings.Join(words[i:], " "), ask); path != "" {
				return path, false
			}
		}
	}
	for len(words) > 0 {
		w := words[0]
		if w != ask.verb && w != "of" && !intentFillers[w] && !intentAsking[w] && !quantityWords[w] && !quantityDigits.MatchString(w) {
			break
		}
		words = words[1:]
	}
	if len(words) > 0 {
		return singleActionTarget("", strings.Join(words, " "), ask), false
	}
	return "", false
}

// A nested command can name the relationship more precisely than the
// child alone. Try "user role" before "role" and never the parent alone.
func childAction(child string, parent []string, ask searchAsk) string {
	for len(parent) > 0 && (parent[0] == "the" || parent[0] == "my" || parent[0] == "our") {
		parent = parent[1:]
	}
	if len(parent) == 0 {
		return ""
	}
	first := stemWord(parent[0])
	switch {
	case child == "to" && first == "campaign" && ask.verb == "update" &&
		(ask.words["cpc"] || ask.words["click"] && ask.words["cost"]):
		// Stripping numbers in "update cpc 12/1 to 12/25 for campaign 4"
		// leaves "to". Let ranking resolve the click cost instead of
		// dropping "to" as filler and updating the campaign itself.
		return ""
	case child == "conversion" && first == "subid" && ask.deletion():
		return "p202 conversion delete-subids"
	case child == "rule" && (first == "rotator" || first == "redirector") && ask.verb == "update":
		return "p202 rotator rule-update"
	case child == "rule" && (first == "rotator" || first == "redirector") && ask.deletion():
		return "p202 rotator rule-delete"
	case child == "link" && first == "landing" && ask.verb == "update":
		return "p202 tracker bulk-urls"
	case child == "aliase": // stemWord removes the final s in aliases.
		child = "alias"
	case child == "key" && first == "user":
		child = "apikey"
	}
	for n := min(2, len(parent)); n > 0; n-- {
		name := strings.Join(parent[:n], " ") + " " + child
		if path := singleActionTarget("", name, ask); path != "" {
			return path
		}
	}
	return ""
}

// Updates, deletions and staged decisions take one ID. Keep noun number until the
// request explicitly selects one member of a group ("one of the users").
func singleActionTarget(resource, clause string, ask searchAsk) string {
	if ask.verb == "apply" || ask.verb == "discard" || ask.deletion() {
		clause = stagedLookupID.ReplaceAllString(clause, "change")
	}
	var subject []string
	for _, word := range positionWords(subjectWords(clause)) {
		if word == ask.verb || intentAsking[word] || word == "the" || word == "a" || word == "an" || word == "my" || word == "our" {
			continue
		}
		subject = append(subject, word)
	}
	subject = withoutRecordID(subject)
	if n := len(subject); n >= 3 && subject[n-1] == "id" && (subject[n-2] == "by" || subject[n-2] == "with") {
		subject = subject[:n-2]
	}
	if len(subject) == 0 {
		return ""
	}
	// A demonstrative must refer to the already selected resource.
	// A following noun confirms its type and cannot switch the target.
	if len(subject) > 1 && (subject[0] == "this" || subject[0] == "that") {
		target := referencedAction(resource, "it", ask)
		if target == "" {
			return ""
		}
		name := strings.Join(subject[1:], " ")
		if name == "one" || singleActionTarget("", name, ask) == target {
			return target
		}
		return ""
	}
	first := subject[0]
	position := ordinalWords[first] || ordinalDigits.MatchString(first) || relativePositions[stemWord(first)]
	if position && len(subject) == 1 {
		return referencedAction(resource, "it", ask)
	}
	selected := len(subject) > 2 && (first == "one" || position) && subject[1] == "of"
	if selected {
		subject = subject[2:]
	} else if len(subject) > 1 && (position || first == "one") {
		subject = subject[1:]
	}
	name := strings.Join(subject, " ")
	if selected {
		switch name {
		case "them", "those", "these":
			return referencedAction(resource, "it", ask)
		}
		// The explicit selection applies to a named plural set.
		subject[len(subject)-1] = stemWord(subject[len(subject)-1])
		name = strings.Join(subject, " ")
	} else {
		switch name {
		case "one", "it", "this", "that":
			return referencedAction(resource, "it", ask)
		}
	}
	// Undoing an upload is a batch operation with its own command.
	if ask.deletion() && (name == "conversions of upload" || name == "conversions from upload" || name == "upload batch") {
		return "p202 conversion undo-upload"
	}
	if ask.deletion() && (name == "staged change" || name == "change") {
		return "p202 change discard"
	}
	if ask.verb == "apply" || ask.verb == "discard" {
		if name == "change" || name == "staged change" {
			return "p202 change " + ask.verb
		}
		return ""
	}
	name = resourceName(name)
	if name == "saved postback" {
		name = "conversion saved postback"
	}
	match := ""
	for path, effect := range commandEffects {
		resource, leaf := path[:strings.LastIndexByte(path, ' ')], path[strings.LastIndexByte(path, ' ')+1:]
		if ask.verb == "update" {
			if effect != effectWrite || leaf != "update" {
				continue
			}
		} else if effect != effectDestructive || (leaf != "delete" && leaf != "erase" && leaf != "remove") {
			continue
		}
		// CLI groups such as "ltv webhooks" use a plural even for one ID.
		// Normalize the command name only. The request retains its quantity.
		full := strings.Join(rawWords(strings.TrimPrefix(resource, "p202 ")), " ")
		if noun := ltvListResources[resource+" list"]; noun != "" {
			full = "ltv " + noun
		}
		if name != full && name != strings.TrimPrefix(full, "ltv ") {
			continue
		}
		if match != "" {
			return ""
		}
		match = path
	}
	return match
}

// Resolve the complete named resource, including a change of subject.
// Multiple matching lookups or a partial name cannot establish a target.
func namedLookup(subject []string) string {
	name := strings.Join(subject, " ")
	if name == "staged change" {
		return "p202 change show"
	}
	if name == "customer" || name == "ltv customer" || name == "customer profile" {
		return "p202 ltv customers"
	}
	var match string
	for path := range commandEffects {
		if (!strings.HasSuffix(path, " get") && !strings.HasSuffix(path, " show")) || !resourceLookup(path) {
			continue
		}
		resource := strings.TrimPrefix(path[:strings.LastIndexByte(path, ' ')], "p202 ")
		full := strings.Join(rawWords(resource), " ")
		if name != full && name != strings.TrimPrefix(full, "ltv ") {
			continue
		}
		if match != "" {
			return ""
		}
		match = path
	}
	return match
}

// An exact plural resource names the collection, not a command which
// needs an ID from that collection. Resolve it before applying the limit.
func collectionPath(nouns []string) string {
	if len(nouns) == 0 {
		return ""
	}
	name := strings.Join(nouns, " ")
	if name == "webhook delivery" || name == "ltv webhook delivery" {
		return "p202 ltv webhooks deliveries"
	}
	if name == "staged change" {
		name = "change"
	}
	for path, noun := range ltvListResources {
		if name == noun || name == "ltv "+noun {
			return path
		}
	}
	if resourceName(name) == "user apikey" {
		return "p202 user apikey list"
	}
	path := "p202 " + strings.ReplaceAll(name, " ", "-") + " list"
	if resourceLookup(path) {
		return path
	}
	return ""
}

// collectionSubject keeps the grammatical number of a named read. A
// position can narrow a collection ("latest deliveries") without naming
// a single member ("latest delivery" or "one of the deliveries").
func collectionSubject(clause string, ask searchAsk) []string {
	if ask.intent != intentRead || !ask.single || pointsBack(clause) {
		return nil
	}
	switch ask.verb {
	case "list", "show", "view", "read", "display", "inspect", "see", "get":
	default:
		return nil
	}
	var nouns []string
	words := positionWords(subjectWords(clause))
	for i, w := range words {
		switch {
		case w == "list" && len(nouns) == 0 && i+1 < len(words) && words[i+1] == "of":
			continue
		case w == "of" && i > 0 && words[i-1] == "list" && len(nouns) == 0:
			continue
		case w == "of" || w == "single":
			return nil
		case w == ask.verb || intentAsking[w] || intentFillers[w] || quantityWords[w] || quantityDigits.MatchString(w) || relativePositions[w] || ordinalWords[w]:
			continue
		}
		nouns = append(nouns, w)
	}
	if n := len(nouns); n > 0 && stemWord(nouns[n-1]) != nouns[n-1] {
		nouns[n-1] = stemWord(nouns[n-1])
		return nouns
	}
	return nil
}

// An explicit child collection needs a filter on the previous resource.
// Only accept relationships declared by the list command's ID flags.
func relatedCollection(tree commandTree, parent, clause string, ask searchAsk) (path, filter string, related bool) {
	if ask.intent != intentRead || (ask.verb != "list" && ask.verb != "show" && ask.verb != "view" && ask.verb != "display") {
		return "", "", false
	}
	fields := subjectWords(clause)
	i := slices.IndexFunc(fields, func(w string) bool { return w == "its" || w == "their" })
	if i < 0 || i+1 == len(fields) {
		return "", "", false
	}
	noun := strings.Join(fields[i+1:], " ")
	collection := collectionSubject(noun, searchAsk{intent: intentRead, single: true, verb: "show"})
	if collection == nil {
		return "", "", false
	}
	path = collectionPath(collection)
	if path != "" && parent != "" {
		for _, doc := range tree.Commands {
			if doc.Path != path {
				continue
			}
			for _, f := range doc.Flags {
				if idSources[strings.ReplaceAll(f.Name, "-", "_")] == parent+" list" {
					return path, "--" + f.Name, true
				}
			}
		}
	}
	return "", "", true
}

// scopedFollowUp resolves references before ranking. An empty path with
// scoped=true means there is no matching operation on the previous resource.
// Do not substitute an unrelated command from the same broad group.
func scopedFollowUp(resource, clause string, ask searchAsk) (path string, scoped bool) {
	words := positionWords(searchTokens(clause))
	if ask.intent == intentChange {
		switch ask.verb {
		case "delete", "erase", "remove":
			return singleActionTarget(resource, clause, ask), true
		case "update":
			// An explicit selection names the target. Generic ranking can
			// otherwise choose an unrelated write whose help mentions it.
			if path := singleActionTarget(resource, clause, ask); path != "" || slices.ContainsFunc(words, selectionPosition) {
				return path, true
			}
		case "apply", "discard":
			if resource == "p202 change" || ask.words["change"] {
				return singleActionTarget(resource, clause, ask), true
			}
		}
		if pointsBack(clause) {
			return referencedAction(resource, clause, ask), true
		}
		// A bare verb or a quantity alone supplies no action target.
		for _, word := range words {
			if word != ask.verb && word != "of" && !intentFillers[word] && !intentAsking[word] && !quantityWords[word] && !relativePositions[word] && !ordinalWords[word] && !quantityDigits.MatchString(word) {
				return "", false
			}
		}
		return "", ask.verb != ""
	}
	// A page check writes the check result even when the request reads
	// like a lookup. Never infer an unrelated check from a pronoun.
	if ask.verb == "check" {
		// Preserve number here. Stemming would turn "first landing
		// pages" into the same target as "first landing page".
		raw := positionWords(subjectWords(clause))
		references := 0
		for i := 0; i < len(raw); i++ {
			w := stemWord(raw[i])
			switch {
			case i > 0 && selectionPosition(raw[i-1]) && raw[i] == "landing" && i+1 < len(raw) && raw[i+1] == "page":
				i++
			case i > 0 && selectionPosition(raw[i-1]) && raw[i] == "page":
				continue
			case w == "it" || w == stemWord("its") || ordinalWords[w] || ordinalDigits.MatchString(w) || relativePositions[w]:
				references++
			case w == "one":
				if references == 0 {
					references++
				}
			case quantityWords[w] || quantityDigits.MatchString(w) || w == "all" || w == "every" || w == "each":
				return "", true
			case w == "check" || intentFillers[w] || intentAsking[w] || w == "tracking" || w == "code" || w == "script":
			default:
				return "", references > 0 || pointsBack(clause)
			}
		}
		if references == 1 && resource == "p202 landing-page" {
			return "p202 landing-page check", true
		}
		return "", references > 0 || pointsBack(clause)
	}
	switch ask.verb {
	case "show", "view", "read", "display", "inspect", "see", "get":
	default:
		return "", false
	}
	if collectionSubject(clause, ask) != nil {
		return "", false
	}
	// A dated read with its own subject can stand alone. The digits in
	// "show clicks for campaign 4 12/1" do not select a position in the
	// previous result. Keep references like "its trackers" scoped.
	if !pointsBack(clause) && strings.ContainsAny(clause, "/-") {
		for _, word := range strings.Fields(clause) {
			word = strings.TrimRight(word, ".!?")
			if selectionDate.MatchString(word) || shortDate.MatchString(word) {
				return "", false
			}
		}
	}
	// Use the original nouns: "a user" selects one but "recent users"
	// cannot supply a single ID for a following action. Only a partitive
	// ("one of the users") can turn a named collection into one item.
	singular, plural, member := false, false, false
	var subject []string
	lookup, _ := lookupWords(clause)
	lookup = positionWords(lookup)
	for i := 0; i < len(lookup); i++ {
		word := lookup[i]
		// A report for "last week" or "last 7 days" names a time span,
		// not a position or a count in the previous list.
		if word == "last" {
			j := i + 1
			if j < len(lookup) && (quantityDigits.MatchString(lookup[j]) || quantityWords[lookup[j]]) {
				j++
			}
			if j < len(lookup) && daySpans[strings.TrimSuffix(lookup[j], "s")] {
				subject = append(subject, lookup[i:j+1]...)
				i = j
				continue
			}
		}
		switch {
		case word == ask.verb || intentAsking[word]:
		case word == "one" || word == "single" || word == "it" || ordinalWords[word] || ordinalDigits.MatchString(word) || relativePositions[stemWord(word)]:
			singular = true
		case word == "of":
			member = singular
		case word == "all" || word == "each" || word == "every" || quantityWords[word] || quantityDigits.MatchString(word):
			plural = true
		case word == "them" || word == "these" || word == "those":
			plural = plural || !member
		case intentFillers[word]:
		default:
			subject = append(subject, word)
		}
	}
	if plural {
		return "", true
	}
	if len(subject) > 0 {
		if member {
			subject[len(subject)-1] = stemWord(subject[len(subject)-1])
		}
		if path := namedLookup(subject); path != "" {
			if path == "p202 conversion postback-auth get" && !ask.readsFor(path, path) {
				return "p202 conversion postback-auth readiness", true
			}
			return path, true
		}
		return "", singular || pointsBack(clause)
	}
	if !singular {
		return "", pointsBack(clause)
	}
	if resource == "p202 ltv customer" {
		return "p202 ltv customers", true // accepts an individual customer ID
	}
	for _, leaf := range []string{" get", " show"} {
		if resourceLookup(resource + leaf) {
			return resource + leaf, true
		}
	}
	return "", true
}

// Match a pronoun to one direct action on the previous resource before
// ranking. "delete one" must not draw a different command into the list
// because its help mentions "one per line".
func referencedAction(resource, part string, ask searchAsk) string {
	if resource == "" || ask.intent != intentChange {
		return ""
	}
	for _, word := range searchTokens(part) {
		if ask.verb != "merge" {
			switch word {
			case "all", "each", "every", "them", "their", "they", "these", "those":
				return ""
			}
		}
		if word != ask.verb && !backPointers[word] && !intentFillers[word] && !intentAsking[word] {
			return ""
		}
	}
	// Ranking synonyms such as reset and delete are not equivalent actions.
	// Use the verbatim leaf, with only explicit resource-specific aliases.
	leaf := ask.verb
	switch {
	case resource == "p202 change" && ask.deletion():
		leaf = "discard"
	case resource == "p202 ltv webhooks" && leaf == "remove":
		leaf = "delete"
	case resource == "p202 ltv customer" && (leaf == "delete" || leaf == "remove"):
		leaf = "erase"
	case resource == "p202 ltv product" && leaf == "create":
		leaf = "upsert"
	}
	path := resource + " " + leaf
	if effect := effectOf(path); effect == effectWrite || effect == effectDestructive {
		return path
	}
	return ""
}

func opensWithGet(part string) bool {
	for _, word := range searchTokens(part) {
		if !intentAsking[word] && !intentFillers[word] {
			return word == "get"
		}
	}
	return false
}

// In "delete one webhook and one integration" only the first part
// supplies the verb. Resolve each named object independently so a
// change-intent search cannot substitute an unrelated write.
func continueDeletion(tree commandTree, previous, part string) string {
	prior := askOf(previous, intentUnstated)
	if !prior.deletion() {
		return ""
	}
	if intent, _ := requestIntent(part, intentUnstated); intent != intentUnstated {
		return ""
	}
	// A quantity can be unsupported. It still belongs to the deletion.
	// Leave explicit lookups to their own resolution below.
	if opensWithGet(part) {
		return ""
	}
	// A qualifier following a comma need not be a second task. Require
	// a known noun, an ID or an explicit quantity to count a new step.
	// Even if the noun itself is ambiguous ("role 5"), keep the action.
	if _, known := namedRecordAction(tree, part, prior, false); !known {
		if _, identified := lookupWords(part); identified {
			return prior.verb
		}
		words := subjectWords(part)
		if len(words) > 0 {
			first := words[0]
			if quantityWords[first] || selectionPosition(first) || first == "all" || first == "another" || first == "one" || first == "each" || first == "every" {
				return prior.verb
			}
		}
		return ""
	}
	return prior.verb
}

// Expand a coordinated read such as "show users 5 and 6" only
// when the noun names a known lookup. Delete and other bulk operations
// must retain the complete set of IDs for their own quantity checks.
func expandLookupIDs(parts []string) []string {
	var out []string
	for _, part := range parts {
		items := strings.Split(part, " and ")
		if len(items) < 2 || invalidRecordSelection(part) {
			out = append(out, part)
			continue
		}
		words := subjectWords(items[0])
		if len(words) < 3 || !recordID.MatchString(words[len(words)-1]) {
			out = append(out, part)
			continue
		}
		switch words[0] {
		case "show", "get", "view", "read", "display", "inspect", "see":
		default:
			out = append(out, part)
			continue
		}
		nouns, ok := lookupWords(items[0])
		if !ok || len(nouns) < 2 {
			out = append(out, part)
			continue
		}
		nouns = nouns[1:]
		nouns[len(nouns)-1] = stemWord(nouns[len(nouns)-1])
		// Use the same polite suffix handling as requestParts. Check
		// the original token too so "-43" cannot turn into ID 43.
		valid := namedLookup(nouns) != ""
		for i, item := range items[1:] {
			id := subjectWords(item)
			if len(id) != 1 || !recordID.MatchString(id[0]) || strings.Fields(item)[0] != id[0] {
				valid = false
				break
			}
			items[i+1] = id[0]
		}
		if !valid {
			out = append(out, part)
			continue
		}
		name := strings.Join(nouns, " ") + " "
		out = append(out, words[0]+" "+name+words[len(words)-1])
		for _, id := range items[1:] {
			out = append(out, name+id)
		}
	}
	return out
}

// A coordinated lookup can share its verb ("show the first campaign
// and the second user"). Only inherit for a named record which resolves
// on its own. requestParts keeps multiple positions on one subject together.
func continueLookup(previous, part string) string {
	if intent, verb := requestIntent(part, ""); intent != "" || verb != "" {
		// "change 6" can name a record under a shared read verb.
		words, id := lookupWords(part)
		if !id || namedLookup(words) != "p202 change show" {
			return ""
		}
	}
	ask := askOf(previous, "")
	if explicitGet(previous) {
		ask.intent, ask.verb = intentRead, "get"
	}
	if ask.intent != intentRead || ask.verb == "check" {
		return ""
	}
	// Both sides of "compare campaign 4 and campaign 5 12/1" are
	// reports. Preserve the verb when interpreting the second period.
	if ask.verb == "compare" && slices.ContainsFunc(strings.Fields(part), shortDate.MatchString) {
		return ask.verb
	}
	if path, scoped := scopedFollowUp("", previous, ask); !scoped || path == "" {
		return ""
	}
	// "Show tracker 7 and 12/25 clicks" includes a second read. Keep
	// the period in the step and rank it as a collection, not a click ID.
	if datedReport(strings.Fields(part)) {
		return "show"
	}
	// A coordinated possessive shares the preceding read verb, but the
	// child is a collection filtered by the parent, never a single record.
	fields := subjectWords(part)
	if len(fields) > 1 && (fields[0] == "its" || fields[0] == "their") &&
		collectionSubject(strings.Join(fields[1:], " "), searchAsk{intent: intentRead, single: true, verb: "show"}) != nil {
		return "list"
	}
	next := askOf(part, intentRead)
	next.intent, next.verb = intentRead, ask.verb
	if path, scoped := scopedFollowUp("", part, next); scoped && path != "" {
		return ask.verb
	}
	return ""
}

// Splitting a sentence strips punctuation and can separate a condition,
// question or negation from the action it qualifies. Never turn a partial
// reading of such a request into an instruction to remove or replace data.
func qualifiedOrder(query string) bool {
	if strings.ContainsAny(query, "?？") {
		return true
	}
	words := requestWords(query)
	for i, word := range words {
		if negates(words, i) || word == "if" || word == "unless" || word == "whether" || word == "but" {
			return true
		}
		if asksLeave[word] && i+1 < len(words) && (words[i+1] == "i" || words[i+1] == "we") {
			return true
		}
	}
	return takesItBack(words)
}

func requiresExplicitOrder(r searchResult) bool {
	return r.Effect == effectDestructive || needsAnOrder(r.Command)
}

// The account filters a spend import. The operation needs a file of
// hourly rows, so a name and an account ID cannot confirm the write.
var spendForAccount = regexp.MustCompile(`(?i)^(?:record|import|upload) (?:ad )?spend ` +
	`(?:[0-9]+(?:[./-][0-9]+)+(?: to [0-9]+(?:[./-][0-9]+)+)? )?for (?:ppc )?account [1-9][0-9]*\b`)

// An explicit request for a campaign's numbers asks for a report.
var campaignNumbers = regexp.MustCompile(`(?i)\bcampaign [1-9][0-9]* numbers\b`)
var campaignGrouping = regexp.MustCompile(`(?i)\bcampaign [1-9][0-9]* (?:numbers )?(?:by |per |over time\b)`)

// A simple data export is a collection read. Require the entire clause
// to match so that a condition on a subsequent action cannot disappear.
func collectionExport(fields []string) bool {
	if len(fields) < 2 || fields[0] != "export" || fields[1] != "clicks" && fields[1] != "conversions" {
		return false
	}
	if len(fields) == 2 {
		return true
	}
	if len(fields) < 5 || fields[2] != "for" || fields[3] != "campaign" || !recordID.MatchString(fields[4]) {
		return false
	}
	return len(fields) == 5 || len(fields) == 7 && fields[5] == "and" &&
		(selectionDate.MatchString(fields[6]) || shortDate.MatchString(fields[6]))
}

// addSearchSteps answers a request of several tasks part by part: when no
// one command is a confident answer for all of it, or when two of its parts
// each begin with a verb ("create a campaign, then make a tracker").
func addSearchSteps(tree commandTree, a *searchAnswer, limit int) {
	parts := expandLookupIDs(requestParts(a.Query))
	if len(parts) < 2 || len(parts) > maxSteps || takesItBack(requestWords(a.Query)) {
		return
	}
	initialGet := explicitGet(parts[0])
	clauses := append([]string(nil), parts...)
	verbs := 0
	for i, p := range parts {
		if i > 0 {
			verb := continueDeletion(tree, clauses[i-1], p)
			if verb == "" {
				verb = continueLookup(clauses[i-1], p)
			}
			// A list can name several independent collections. Only
			// inherit the verb for a complete, known plural resource.
			if intent, _ := requestIntent(p, ""); verb == "" && intent == "" && askOf(clauses[i-1], "").verb == "list" {
				collection := searchAsk{intent: intentRead, single: true, verb: "show"}
				if collectionPath(collectionSubject(p, collection)) != "" {
					verb = "list"
				}
			}
			if verb != "" {
				clauses[i] = verb + " " + p
			}
		}
		// An export can read or write, so it has no default intent.
		// "Export clicks" still names its own task beside "list users".
		fields := strings.Fields(strings.ToLower(clauses[i]))
		if collectionExport(fields) {
			clauses[i] = "list " + strings.Join(fields[1:], " ")
		}
		export := len(fields) > 1 && fields[0] == "export" && reportSubjects[stemWord(fields[1])]
		if intent, _ := requestIntent(clauses[i], ""); intent != "" || export || explicitGet(clauses[i]) {
			verbs++
		}
	}
	if a.GoodMatch && verbs < 2 {
		return
	}
	resultLimit := limit
	if limit > stepResults {
		limit = stepResults
	}
	intent, group, resource := a.Intent, "", ""
	collectionOnly, previousList := false, false
	hasScopedAction, invalidSelection := false, false
	var tentative *searchResult
	commands := commandsByName(tree)
	qualified := qualifiedOrder(a.Query)
	// An unrecognized fragment may constrain an earlier or later order.
	// "Once I approve" contains a verb but does not give an instruction.
	for _, clause := range clauses {
		// Export has no intent of its own, but it is an instruction.
		tokens := searchTokens(clause)
		_, verb := openingVerb(tokens)
		if verb == "" && !opensWithGet(clause) && (len(tokens) == 0 || tokens[0] != "export") {
			qualified = true
			break
		}
	}
	for i, p := range parts {
		ask := askOf(clauses[i], intent)
		if (i == 0 && initialGet) || (i > 0 && explicitGet(clauses[i])) {
			ask.intent, ask.verb = intentRead, "get"
		}
		clause := clauses[i]
		if ask.intent == intentChange {
			clause = actionClause(clause)
		}
		if pointsBack(clause) || ask.words["its"] || ask.words[stemWord("its")] || ask.words["their"] {
			ask.group = group
		}
		// A named collection supplies the type for an explicit selection,
		// but not an implicit ID for "delete it".
		decision := resource == "p202 change" && (ask.verb == "apply" || ask.verb == "discard")
		lookupReference := ask.intent == intentRead || ask.verb == ""
		child, filter, related := relatedCollection(tree, resource, clause, ask)
		parentList := previousList || collectionOnly
		if collectionOnly || ((ask.deletion() || decision || lookupReference) && previousList) {
			selected := false
			words := searchTokens(clause)
			for j, w := range words {
				if w == "one" && j > 0 && (words[j-1] == stemWord("this") || words[j-1] == "that") {
					continue
				}
				if w == "one" || ordinalWords[w] || ordinalDigits.MatchString(w) || relativePositions[w] {
					selected = true
				}
			}
			if !selected {
				resource = ""
			}
		}
		collection := collectionSubject(clause, ask)
		if previousList && ask.verb == "" && ask.intent == intentRead {
			// "list users and customers" names a second collection. Resolve
			// it in the same way as "show customers", including LTV nouns.
			collection = collectionSubject(clause, searchAsk{intent: intentRead, single: true, verb: "show"})
		}
		// Explicit lists already use previousList, which also permits
		// operations on a collection such as merging customers.
		collectionOnly = len(collection) != 0 && ask.verb != "list"
		var part searchAnswer
		target, scoped := scopedFollowUp(resource, clause, ask)
		// Once a multi-step request exists, an ambiguous continuation
		// cannot use the generic write ranking in place of a deletion.
		if i > 0 && ask.verb == "" && ask.intent == intentChange && askOf(clauses[i-1], intentUnstated).deletion() {
			target, scoped = "", true
		}
		if ask.recordAction() {
			path, known := namedRecordAction(tree, clause, ask, false)
			if !known && !pointsBack(clause) {
				// A thing may go by another name than its command:
				// "delete api key 7" is an order too.
				path = orderedCommand(clause, commands)
				known = path != ""
			}
			if known {
				target, scoped = path, true
				hasScopedAction = true
			} else if clauses[i] != p {
				// A continuation with no definite target cannot authorize
				// generic change suggestions for its nouns.
				hasScopedAction = true
				if !scoped {
					target, scoped = "", true
				}
			} else if previousList && pointsBack(clause) {
				hasScopedAction = true
			}
		}
		if !parentList && ask.verb == "update" && len(a.Steps) > 0 {
			if path := fieldAfterLookup(tree, a.Steps[len(a.Steps)-1], clause, ask); path != "" {
				target, scoped = path, true
			}
		}
		// A decision about one list member leaves the original list
		// available to another explicit position, never to a bare "it".
		keepChangeList := previousList && decision && resource == "p202 change" && target != ""
		previousList = ask.intent == intentRead && ask.verb == "list"
		// "Get Links" can make a link. Treat get as a read only
		// for a reference to an earlier result.
		if len(a.Steps) > 0 && ask.verb == "" {
			for _, word := range searchTokens(p) {
				if intentAsking[word] || intentFillers[word] {
					continue
				}
				if word == "get" {
					lookup := ask
					lookup.intent, lookup.verb = intentRead, "get"
					if path, ok := scopedFollowUp(resource, p, lookup); ok {
						ask, target, scoped = lookup, path, true
					}
				}
				break
			}
		}
		// Respect a single-record action even in the first clause. Generic
		// ranking must never turn a rejected group into a single ID.
		staged := scoped && (ask.verb == "apply" || ask.verb == "discard")
		// A resolved reference belongs to the earlier record. Keep
		// descriptive questions with no resolved action in normal ranking.
		resolvedReference := ask.deletion() && target != "" && pointsBack(clause)
		hasScopedAction = hasScopedAction || staged || (scoped && (ask.verb == "update" || resolvedReference))
		scoped = scoped && (len(a.Steps) > 0 || ask.recordAction() || staged || (ask.intent == intentRead && target != ""))
		if invalidRecordSelection(clause) {
			invalidSelection = true
			target, scoped, hasScopedAction = "", true, true
			related = false
		}
		if related && i > 0 {
			target, scoped, hasScopedAction = child, true, true
			previousList, collectionOnly = true, true
		}
		if scoped {
			part = directStep(tree, target, []string{resource, ask.verb})
			// In "show tracker 9 then show campaign 4 by country", 4 is
			// a report filter, not a quantity from the previous lookup.
			// Only a read-only report can replace an unresolved step.
			if target == "" && ask.intent == intentRead && !invalidSelection &&
				!pointsBack(clause) && campaignGrouping.MatchString(clause) {
				report := searchRequest(tree, clause, limit, ask)
				if len(report.Results) > 0 {
					first := report.Results[0]
					if first.Effect == effectRead && strings.HasPrefix(first.Command, "p202 report ") {
						part, scoped = report, false
					}
				}
			}
		} else {
			part = searchRequest(tree, clause, limit, ask)
			if path := collectionPath(collection); path != "" {
				part = directStep(tree, path, append([]string{"list"}, collection...))
			}
		}
		if related && i > 0 && filter != "" && part.GoodMatch {
			result := &part.Results[0]
			prior := clauses[i-1]
			if _, identified := lookupWords(prior); identified && !parentList {
				fields := subjectWords(prior)
				if id := fields[len(fields)-1]; recordID.MatchString(id) {
					result.Try = result.Command + " " + filter + " " + id
				}
			}
			if result.Try == "" {
				result.Short += ". Filter each parent with " + filter
			}
		}
		if qualified && len(part.Results) > 0 && requiresExplicitOrder(part.Results[0]) {
			// Keep a command the whole request also named discoverable,
			// without endorsing the action from an incomplete clause.
			if len(a.Results) > 0 && a.Results[0].Command == part.Results[0].Command && p == clause {
				said := statedActions(requestWords(a.Query))
				if !said.rulesOut(part.Results[0].Command) && said.mentions(part.Results[0].Command) {
					r := a.Results[0]
					tentative = &r
				}
			}
			part.GoodMatch, part.Results = false, []searchResult{}
			a.GoodMatch, a.named, a.share = false, false, 0
		}
		step := searchStep{Part: p, Intent: ask.intent, GoodMatch: part.GoodMatch, UnknownTerms: part.UnknownTerms, Results: part.Results}
		if t := part.notInCLI; t != nil {
			step.NotInCLI = t.Instead
		}
		// A resolved singular lookup has already verified the subject.
		// All other steps must establish their own subject from scratch.
		if keepChangeList && part.GoodMatch {
			resource, previousList = "p202 change", true
		} else if scoped && ask.intent == intentRead && part.GoodMatch {
			resource = target[:strings.LastIndexByte(target, ' ')]
			if noun := ltvListResources[target]; noun != "" && !strings.HasSuffix(target, " list") {
				resource += " " + noun
			}
		} else {
			lookup := step
			if collectionOnly {
				lookup.Part = "list " + strings.Join(collection, " ")
			}
			// A second resource may inherit "list" without repeating it.
			// Keep the collection distinct from a selected record.
			if ask.intent == intentRead && len(part.Results) > 0 {
				path := part.Results[0].Command
				previousList = previousList || strings.HasSuffix(path, " list") || ltvListResources[path] != ""
			}
			resource = stepResource(lookup)
		}
		// Repeating a record type under an inherited lookup verb
		// selects several records. Keep both lookups, but a pronoun
		// cannot pick just the last ID for a subsequent action.
		if i > 0 && clauses[i] != p && ask.intent == intentRead && part.GoodMatch && len(part.Results) > 0 {
			prev := a.Steps[i-1]
			if prev.GoodMatch && len(prev.Results) > 0 && prev.Results[0].Command == part.Results[0].Command {
				collectionOnly = true
				previousList = true
			}
		}
		group = ""
		if len(part.Results) > 0 {
			group = commandGroup(part.Results[0].Command)
		}
		intent = ask.intent
		a.Steps = append(a.Steps, step)
	}
	if hasScopedAction {
		ranked := a.Results
		keepSelectedActions(a, resultLimit)
		if len(a.Results) == 0 && !invalidSelection {
			if tentative != nil {
				a.Results = append(a.Results, *tentative)
			} else {
				// A qualification can rule out execution without ruling out
				// discovery. Use the positive clause, never an excluded noun.
				ask := askOf(clauses[0], intentUnstated)
				said := statedActions(requestWords(clauses[0]))
				if !said.notToDo && (ask.recordAction() || ask.verb == "discard" || ask.verb == "apply") {
					path, _ := recordActionCandidate(tree, clauses[0], ask, true)
					if path != "" && !said.rulesOut(path) {
						a.Results = ranked
						a.showSelection(tree, path, resultLimit)
						return
					}
				}
			}
		}
	} else if a.Intent == intentRead && len(a.Steps) > 1 && !askOf(a.Query, intentRead).requestsCheck {
		prioritizeReadSteps(a, resultLimit)
	}
	// A command no part asks for only gathered words from several of them.
	if a.GoodMatch && len(a.Results) > 0 && !slices.ContainsFunc(a.Steps, func(s searchStep) bool {
		return len(s.Results) > 0 && s.Results[0].Command == a.Results[0].Command
	}) {
		a.GoodMatch, a.named, a.share = false, false, 0
	}
	a.Hint = fmt.Sprintf(stepsHint, len(a.Steps))
	if doubtOrders(commands, a, clauses) {
		a.Hint += " " + doubtedHint
	}
	if !a.GoodMatch {
		a.Hint += " " + weakMatchHint
	}
}

// doubtOrders holds the steps to the rule for a whole request
// (ordersAmong), and reports whether it took the confidence from one. The
// command stays listed.
func doubtOrders(commands map[string]*commandInfo, a *searchAnswer, clauses []string) bool {
	paths, found, needed := make([]string, len(a.Steps)), make([]string, len(a.Steps)), false
	for i, step := range a.Steps {
		if step.GoodMatch && len(step.Results) > 0 {
			found[i] = step.Results[0].Command
		}
		if len(step.Results) > 0 && requiresExplicitOrder(step.Results[0]) {
			paths[i] = step.Results[0].Command
			needed = needed || step.GoodMatch
		}
	}
	if !needed {
		return false
	}
	doubted := false
	for i, ordered := range ordersAmong(a.Query, clauses, paths, found, commands) {
		if paths[i] != "" && a.Steps[i].GoodMatch && !ordered {
			a.Steps[i].GoodMatch, doubted = false, true
		}
	}
	return doubted
}

// Prioritize the requested reads before truncating the answer. A step's
// best match may be outside the whole request's top results at a small limit.
func prioritizeReadSteps(a *searchAnswer, limit int) {
	ordered := make([]searchResult, 0, len(a.Results))
	seen := make(map[string]bool)
	for _, step := range a.Steps {
		if step.Intent != intentRead || len(step.Results) == 0 {
			continue
		}
		r := step.Results[0]
		if r.Effect == effectRead && !seen[r.Command] {
			seen[r.Command] = true
			ordered = append(ordered, r)
		}
	}
	if len(ordered) == 0 {
		return
	}
	if len(a.Results) == 0 || ordered[0].commandLine() != a.Results[0].commandLine() {
		a.GoodMatch, a.named, a.share = false, false, 0
	}
	for _, r := range a.Results {
		if !seen[r.Command] {
			ordered = append(ordered, r)
		}
	}
	a.Results = ordered[:min(len(ordered), limit)]
}

// Never combine a single-record action from one task with a noun from another.
// Apply the result limit after resolving each task independently.
func keepSelectedActions(a *searchAnswer, limit int) {
	seen := map[string]bool{}
	a.Results = []searchResult{}
	a.GoodMatch, a.named, a.share = false, false, 0
	for _, step := range a.Steps {
		if len(step.Results) == 0 || (!step.GoodMatch && step.Results[0].Effect != effectRead) {
			continue
		}
		r := step.Results[0]
		if !seen[r.Command] {
			seen[r.Command] = true
			a.Results = append(a.Results, r)
			if len(a.Results) == limit {
				break
			}
		}
	}
}

// readFirst finishes the answer to a read request: a first result that is
// not with its answers is no confident answer, and the best-ranked command
// that changes data is named when it matched more of the words than the
// first, since the reads were put ahead of it on the strength of one verb.
func readFirst(a *searchAnswer, ask searchAsk, ordered []effectCandidate) {
	if ask.intent != intentRead || len(a.Results) == 0 {
		return
	}
	for _, f := range ordered {
		switch tier := f.tier; {
		case f.command == a.Results[0].Command && tier != 0:
			a.GoodMatch = false
			a.Hint = "No command that only reads matches; these change data. " + weakMatchHint
			return
		case tier != 0:
			if math.Round(f.coverage*100)/100 > a.Results[0].Coverage {
				a.Hint = strings.TrimSpace(fmt.Sprintf("Read as a request to read, so commands that only read come first; `%s` (%s) matched more of its words. %s",
					f.command, effectOfLine(f.command, f.try), a.Hint))
			}
			return
		}
	}
}
