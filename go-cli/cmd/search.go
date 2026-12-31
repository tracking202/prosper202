package cmd

import (
	"fmt"
	"io"
	"math"
	"net/netip"
	"os"
	"slices"
	"sort"
	"strings"
	"unicode"

	"github.com/spf13/cobra"
)

// `p202 search <words>` finds the command for a task, offline, with the table
// in search_index.go. It hands back candidates, best first, for the caller to
// check with --help or --dry-run; each carries how much of the query it
// matched, and good_match says whether the first is a confident answer.

const (
	defaultSearchLimit = 5
	// goodScore is the score that makes a first result a confident answer.
	goodScore = 7.75
	// quietShare is the likelihood --quiet, which prints a command for a
	// script to run, wants of the first result besides.
	quietShare = 0.5
	// spokenFor is how much of a score a word must give before it counts as
	// matching a command whose own text does not have it.
	spokenFor = 0.5
)

// weakMatchHint is what a search with no confident answer says to do next.
const weakMatchHint = "None of these? `p202 commands --brief` lists every command with the web UI page it does."

// searchStopwords carry no meaning for finding a command. They are held
// stemmed (searchStopwordSet), since a query word is stemmed before it is
// compared: "this" is "thi" by then, and was kept as a search term.
var searchStopwords = []string{
	"a", "an", "the", "by", "per", "of", "for", "to", "in", "on", "at", "with", "from", "into", "as", "about",
	"my", "me", "i", "we", "our", "us", "you", "your", "it", "its", "they", "them", "their", "there",
	"how", "do", "does", "did", "done", "can", "what", "which", "is", "are", "was", "were", "be", "been",
	"has", "have", "had", "will", "would", "should", "could", "please", "just", "so", "if", "then",
	"and", "or", "all", "each", "every", "any", "some", "want", "need", "that", "this", "p202",
}

var searchStopwordSet = func() map[string]bool {
	out := map[string]bool{}
	for _, w := range searchStopwords {
		out[stemWord(w)] = true
	}
	return out
}()

// searchSynonymGroups are words an operator uses for the same thing. Each
// word in a group also finds the others.
var searchSynonymGroups = [][]string{
	{"referrer", "referer"},
	{"traffic", "click", "visit"},
	{"offer", "campaign"},
	{"dead", "broken", "retired", "unreachable"},
	{"undo", "revert", "rollback", "restore"},
	{"link", "url"},
	{"conversion", "lead"},
	{"revenue", "income"},
	{"profit", "net"},
	{"cost", "spend"},
	// "get rid of": "rid" says nothing else.
	{"delete", "remove", "rid"},
	// "set up" is the compound below: setting a thing up is making one.
	{"create", "add", "new", "set up"},
	// "change my timezone", "edit a campaign": the words people use for an
	// update.
	{"update", "edit", "modify", "change", "set"},
	{"server", "instance", "install"},
	{"breakdown", "group", "dimension"},
	{"geo", "country"},
	{"lp", "landing"},
	{"source", "ppc"},
	{"login", "signin"},
}

var searchSynonyms = func() map[string][]string {
	out := map[string][]string{}
	for _, group := range searchSynonymGroups {
		for _, w := range group {
			for _, other := range group {
				if other != w {
					out[stemWord(w)] = append(out[stemWord(w)], stemWord(other))
				}
			}
		}
	}
	return out
}()

// searchCompounds join two words people write apart, or with a hyphen,
// into one: "real time", "real-time" and "realtime" are one word, where
// "time" alone means a period. The pair is
// read after stemming ("sub ids" is "subid"), in the query and in every
// indexed text alike.
var searchCompounds = map[[2]string]string{
	{"real", "time"}: "realtime",
	{"sign", "in"}:   "signin",
	{"log", "in"}:    "login",
	{"sub", "id"}:    "subid",
	{"e", "mail"}:    "email",
	{"web", "hook"}:  "webhook",
	{"post", "back"}: "postback",
	// One verb, kept apart from the UI's Setup section: "set" alone read as
	// update, and "up" began update, upload and upgrade.
	{"set", "up"}: "set up",
}

// stemWord folds the plural forms a query and a description may disagree
// on: links -> link, entries -> entry, addresses -> address, ips -> ip.
// Three letters is long
// enough: "IPs" and "ads" are plurals, and a short word that is not one
// ("ios", "sms") folds the same way on both sides, so it still matches
// itself.
func stemWord(w string) string {
	switch {
	case len(w) > 4 && strings.HasSuffix(w, "ies"):
		return w[:len(w)-3] + "y"
	case len(w) > 4 && strings.HasSuffix(w, "sses"):
		return w[:len(w)-2]
	case len(w) >= 3 && strings.HasSuffix(w, "s") && !strings.HasSuffix(w, "ss"):
		return w[:len(w)-1]
	}
	return w
}

// rawWords are the words of text in lower case, as they are written.
func rawWords(text string) []string {
	return strings.FieldsFunc(strings.ToLower(text), func(r rune) bool {
		return !unicode.IsLetter(r) && !unicode.IsDigit(r)
	})
}

// searchTokens splits text into lower-case, stemmed words, with compounds
// joined.
func searchTokens(text string) []string {
	fields := rawWords(text)
	stems := make([]string, len(fields))
	for i, f := range fields {
		stems[i] = stemWord(f)
	}
	out := make([]string, 0, len(stems))
	for i := 0; i < len(stems); i++ {
		if i+1 < len(stems) {
			if joined, ok := searchCompounds[[2]string{stems[i], stems[i+1]}]; ok {
				out = append(out, joined)
				i++
				continue
			}
		}
		out = append(out, stems[i])
	}
	return out
}

// meaningfulTokens are the words of text a query would search for: no
// stopwords, no single letters (the "s" of "what's"), no repeats.
func meaningfulTokens(text string) []string {
	var out []string
	seen := map[string]bool{}
	for _, t := range searchTokens(text) {
		if len(t) < 2 || searchStopwordSet[t] || courtesies[t] || seen[t] {
			continue
		}
		seen[t] = true
		out = append(out, t)
	}
	return out
}

// splitPage separates a page under a section ("Analyze › Text Ads") into
// its section and label; a top-level page has no section.
func splitPage(page string) (section, label string) {
	if i := strings.Index(page, "›"); i >= 0 {
		return strings.TrimSpace(page[:i]), strings.TrimSpace(page[i+len("›"):])
	}
	return "", page
}

// searchQueryTerms turns the query into the words searched for.
func searchQueryTerms(words []string) []string {
	return meaningfulTokens(strings.Join(words, " "))
}

type searchResult struct {
	// Effect is what running it does: read, write or destructive
	// (command_effects.go). WritesWith are the flags that make a read write.
	Effect     commandEffect `json:"effect"`
	WritesWith []string      `json:"writes_with,omitempty"`

	Command string  `json:"command"`
	Short   string  `json:"short"`
	Score   float64 `json:"score"`
	// Coverage is the share of the query's words the command matched.
	Coverage float64  `json:"coverage"`
	Matched  []string `json:"matched"`
	Try      string   `json:"try,omitempty"`
}

// searchAnswer is what a search prints: candidates, best first, and whether
// the first is a confident answer.
type searchAnswer struct {
	// Intent is what the request asks for, read or change, by its verb;
	// "unstated" when it has none (search_effect.go).
	Intent searchIntent `json:"intent"`

	Query string   `json:"query"`
	Terms []string `json:"terms"`
	// UnknownTerms are the query's words that neither the index nor any
	// command's own text has: a name or id of the asker's own, a thing the
	// commands lack, or a typo. Not a verdict.
	UnknownTerms []string `json:"unknown_terms"`
	GoodMatch    bool     `json:"good_match"`
	// Hint is the next step when the first result is not a confident answer.
	// A table prints it below the list; an agent gets JSON, so it is here too,
	// or an agent holding weak candidates is never pointed at the catalog.
	Hint    string         `json:"hint,omitempty"`
	Results []searchResult `json:"results"`
	Steps   []searchStep   `json:"steps,omitempty"`

	// needsSelection marks a discovery result that a caller without a
	// confidence indicator must withhold.
	needsSelection bool

	// notInCLI is the UI page (or task) no command does, when the query
	// names it.
	notInCLI *taskInfo
	// share is how likely the first result is among all commands, by its
	// score; named, that the query is its page or phrase, or names its record.
	share float64
	named bool
}

// inflectedBases are what an inflected word may be a form of: "imported" →
// import, "charged" → charge, "putting" → put, "matche" (the plural fold of
// "matches") → match.
func inflectedBases(w string) []string {
	n := len(w)
	doubled := func(stem string) bool {
		k := len(stem)
		return k >= 2 && stem[k-1] == stem[k-2] && !strings.ContainsRune("aeiouls", rune(stem[k-1]))
	}
	switch {
	case n > 4 && strings.HasSuffix(w, "ied"):
		return []string{w[:n-3] + "y"}
	case n > 4 && strings.HasSuffix(w, "ed"):
		stem := w[:n-2]
		out := []string{stem, w[:n-1]} // imported → import, charged → charge
		if doubled(stem) {
			out = append(out, stem[:len(stem)-1]) // stopped → stop
		}
		return out
	case n > 5 && strings.HasSuffix(w, "ing"):
		stem := w[:n-3]
		out := []string{stem, stem + "e"} // tracking → track, updating → update
		if doubled(stem) {
			out = append(out, stem[:len(stem)-1]) // putting → put
		}
		return out
	case n > 3 && strings.HasSuffix(w, "e"):
		return []string{w[:n-1]}
	}
	return nil
}

// foldTerm puts an inflected word the index does not know into the form it
// does. Only a word the index has is an answer, so a suffix rule never
// invents a match; an irregular form stays unknown.
func foldTerm(ix *searchIndex, w string) (string, bool) {
	if isNumber(w) {
		return w, true
	}
	if ix.has(w) {
		return w, true
	}
	for _, base := range inflectedBases(w) {
		if ix.has(base) {
			return base, true
		}
	}
	return w, false
}

// searchWords are the words the index is asked for: every word of the text,
// "how" and "my" included, since what kind of request it is hangs on them.
// A word a grouping cue names ("clicks per campaign") is asked for as that
// too, by:campaign: "per campaign" is a breakdown, where "cost per click" is
// a price.
func searchWords(text string) []string {
	var tokens []string
	for _, t := range searchTokens(text) {
		switch {
		case isNumber(t):
			tokens = append(tokens, numberWord)
		case !courtesies[t]:
			tokens = append(tokens, t)
		}
	}
	out := append([]string{}, tokens...)
	for i, t := range tokens {
		if !groupingCues[t] {
			continue
		}
		for _, next := range tokens[i+1:] {
			if !searchStopwordSet[next] {
				out = append(out, "by:"+next)
				break
			}
		}
	}
	return out
}

// numberWord stands for every number: "goal 1" and "goal 2" ask the same.
const numberWord = "#"

// courtesies say nothing about the task, and as words would only thin it.
var courtesies = map[string]bool{"please": true, "pls": true, "kindly": true, "thank": true, "hey": true, "hi": true, "hello": true}

func isNumber(w string) bool {
	return strings.Trim(w, "0123456789") == ""
}

var groupingCues = map[string]bool{"per": true, "by": true, "each": true, "grouped": true}

func distinct(words []string) []string {
	var out []string
	seen := map[string]bool{}
	for _, w := range words {
		if !seen[w] {
			seen[w] = true
			out = append(out, w)
		}
	}
	return out
}

// commandLine is what a result offers to run: its try line, or the command.
func (r searchResult) commandLine() string {
	if r.Try != "" {
		return r.Try
	}
	return r.Command
}

func runSearch(tree commandTree, words []string, limit int) searchAnswer {
	query := strings.Join(words, " ")
	answer := searchRequest(tree, query, limit, askOf(query, intentUnstated))
	// A fully parsed order can contain a name with apparent separators
	// and verbs. No part of that name is a second task.
	if answer.named && answer.GoodMatch && len(answer.Results) > 0 && needsAnOrder(answer.Results[0].Command) {
		return answer
	}
	if answer.notInCLI == nil && len(answer.Results) > 0 {
		addSearchSteps(tree, &answer, limit)
	}
	return answer
}

// A relationship can carry both a child ID and a parent ID. Only
// accept that interpretation for a complete, already parsed order.
func multipleRecordIDs(query, path string) bool {
	// The order parser already required one valid cutoff. The day,
	// month and year are not separate identifiers.
	if path == "p202 system retention delete-before" {
		return false
	}
	// Count a structured ID once, using the same command-specific rules
	// as the order parser. The components of an address are not click IDs.
	if pattern := idsOf[strings.TrimPrefix(path, "p202 ")]; pattern != nil {
		query = pattern.ReplaceAllString(query, "1")
	}
	ids := 0
	for _, w := range subjectWords(query) {
		if w == "from" || w == "of" || w == "for" {
			ids = 0
		}
		if recordID.MatchString(w) {
			ids++
			if ids > 1 {
				return true
			}
		}
	}
	return false
}

// An address identifies a filter to look up. Removing it needs the entry
// ID. Match the whole subject so a request to delete clicks stays distinct.
func clickFilterByAddress(query, verb string) bool {
	fields := withoutPoliteSuffix(strings.Fields(strings.TrimRight(strings.ToLower(query), " .!?")))
	if len(fields) < 3 {
		return false
	}
	if _, err := netip.ParseAddr(strings.TrimRight(fields[len(fields)-1], ".!?")); err != nil {
		return false
	}
	var noun []string
	for _, word := range rawWords(strings.Join(fields[:len(fields)-1], " ")) {
		if word != verb && !articles[word] && !intentAsking[word] {
			noun = append(noun, word)
		}
	}
	switch strings.TrimSuffix(strings.Join(noun, " "), " for") {
	case "click filter", "click filter entry", "click filter list", "click filter list entry":
		return true
	}
	return false
}

// searchRequest ranks the commands for one request, or one part of one.
func searchRequest(tree commandTree, query string, limit int, ask searchAsk) searchAnswer {
	words := []string{query}
	// "Show landing pages" names the list, even when a different group
	// has a literal show subcommand. Only normalize exact plural resources.
	nouns := collectionSubject(query, ask)
	if nouns != nil {
		if strings.Join(nouns, " ") == "staged change" {
			nouns = nouns[1:]
		}
		if resourceLookup("p202 " + strings.Join(nouns, "-") + " list") {
			words = []string{"list " + strings.Join(nouns, " ")}
		}
	}
	// "Create one tracker" names the same target as "create a tracker".
	// Keep the original query for display, and preserve "one of" references.
	if fields := strings.Fields(query); len(fields) >= 3 && ask.intent == intentChange &&
		strings.EqualFold(fields[0], ask.verb) && strings.EqualFold(fields[1], "one") &&
		!strings.EqualFold(fields[2], "of") {
		fields[1] = "a"
		words = []string{strings.Join(fields, " ")}
	}
	terms := searchQueryTerms(words)
	// A tracking link is a tracker URL. Normalize this noun phrase only for
	// a lookup, leaving requests to make links or inspect postbacks intact.
	if ask.intent == intentRead && !ask.words["postback"] {
		for i := 1; i < len(terms); i++ {
			if (terms[i-1] == "tracking" || terms[i-1] == "tracker") && (terms[i] == "url" || terms[i] == "link") {
				terms[i-1], terms[i] = "tracker", "url"
			}
		}
	}
	answer := searchAnswer{Query: query, Terms: terms, UnknownTerms: []string{}, Intent: ask.intent, Results: []searchResult{}}
	if len(terms) == 0 {
		return answer
	}
	// Resolve an explicit record ID just as we would in a sequence.
	// Ranking on its own may prefer a related command, e.g. preferences.
	if ask.single && !invalidRecordSelection(query) {
		if _, identified := lookupWords(query); identified {
			if explicitGet(query) {
				ask.intent, ask.verb = intentRead, "get"
				answer.Intent = intentRead
			}
			if ask.intent == intentRead {
				if target, scoped := scopedFollowUp("", query, ask); scoped && target != "" {
					exact := directStep(tree, target, terms)
					if exact.GoodMatch {
						answer.Results, answer.GoodMatch, answer.named = exact.Results, true, true
						return answer
					}
				}
			}
		}
	}
	if ask.intent == intentRead && ask.requestsCheck {
		if path := urlCheckTarget(query); path != "" {
			exact := directStep(tree, path, terms)
			if exact.GoodMatch {
				answer.Results = exact.Results
				answer.GoodMatch = path != "p202 conversion postback-url"
				answer.named = answer.GoodMatch
				if !answer.GoodMatch {
					answer.Hint = "This shows the postback URL. It does not test delivery."
				}
				return answer
			}
		}
	}
	ix := loadedSearchIndex()
	terms = nil
	for _, t := range answer.Terms {
		folded, known := foldTerm(ix, t)
		if !known {
			answer.UnknownTerms = append(answer.UnknownTerms, t)
		}
		terms = append(terms, folded)
	}
	terms = distinct(terms)
	answer.Terms = terms
	asked := searchWords(query)
	for i, w := range asked {
		asked[i], _ = foldTerm(ix, w)
	}

	commands, shorts := map[string]*commandInfo{}, map[string]string{}
	for i := range tree.Commands {
		c := &tree.Commands[i]
		commands[c.Path], shorts[c.Path] = c, c.Short
	}
	var ranked []tableScore
	// "how do I xyzzy" is no question about "how do I".
	if len(answer.UnknownTerms) < len(terms) {
		for _, s := range ix.score(asked) {
			if commands[s.command] != nil && s.score > 0 {
				ranked = append(ranked, s)
			}
		}
	}
	request := requestWords(query)
	said := statedActions(request)
	keepActionInCharge(ranked, said)
	literal := putCommandNamedFirst(tree, &ranked, query)
	ordered := literal || putOrderedFirst(&ranked, query, commands)
	// An explicit command name or a fully parsed order has already resolved
	// the action. Do not reinterpret its first word as a different verb.
	if ordered {
		ask.intent = intentChange
		if effectOf(ranked[0].command) == effectRead {
			ask.intent = intentRead
		}
		answer.Intent = ask.intent
	}
	// "Campaign 7" is one campaign, not the Campaigns page.
	if answer.named = ordered; !ordered && !containsString(asked, numberWord) {
		answer.named = putNamedTaskFirst(tree, &ranked, terms, said) || putListFirst(tree, ranked, terms)
	}
	if ask.deletion() && !said.notToDo && clickFilterByAddress(query, ask.verb) {
		answer.showSelection(tree, "p202 click-filter list remove", limit)
		answer.Hint = "Use `p202 click-filter list` to find the entry ID, then check `p202 click-filter list remove --help`."
		return answer
	}
	// Even a complete order can contain zero or a zero-padded ID. Check
	// the original spelling before accepting the order parser's numbers.
	if invalidRecordSelection(query) && (ordered || len(requestParts(query)) <= 1) {
		return answer
	}
	singleRequest := !said.notToDo && (ask.single || len(requestParts(query)) == 1)
	campaignReport := singleRequest && ask.intent == intentRead && ask.words["campaign"] && campaignNumbers.MatchString(query)
	if singleRequest && !campaignReport && ask.words["spend"] && spendForAccount.MatchString(query) {
		answer.showSelection(tree, "p202 spend import", limit)
		answer.Hint = "Provide a JSON file of hourly ad spend and preview it with --dry-run."
		return answer
	}
	if answer.named {
		answer.UnknownTerms = []string{}
	}
	if len(answer.UnknownTerms) > 0 {
		answer.UnknownTerms = saidByNoCommand(tree, shorts, answer.UnknownTerms)
	}
	if len(ranked) == 0 && len(answer.UnknownTerms) < len(terms) {
		ranked = saidInTheirText(tree, shorts, terms)
	}
	topic, line := ask.setupTopic()
	if read := ask.lookupTopic(); read != "" {
		topic = read
	} else if ask.customerErasure() {
		topic = "p202 ltv customer erase"
	} else if ask.verb == "set" {
		if target := setAmountTarget(query); target != "" {
			topic, line = target, ""
		}
	}
	if !ordered && !said.notToDo && commands[topic] != nil && !said.rulesOut(topic) {
		putFirst(&ranked, topic)
		answer.named = false
	} else {
		topic = ""
	}
	candidates := orderByEffect(ranked, commands, shorts, terms, ask, said)
	if !ordered {
		listForSeveral(candidates, query)
	}
	if ordered && len(ranked) > 0 {
		for i, f := range candidates {
			if f.command == ranked[0].command {
				f.tier = 0
				copy(candidates[1:i+1], candidates[:i])
				candidates[0] = f
				break
			}
		}
	}
	if len(candidates) > 0 && candidates[0].command != ranked[0].command {
		answer.named, ordered = false, false
	}
	ranked = ranked[:0]
	for _, candidate := range candidates {
		ranked = append(ranked, candidate.tableScore)
	}
	// A campaign ID filters the report. Fall back to the summary only
	// when ranking found no report, preserving any requested grouping.
	if campaignReport && (len(ranked) == 0 || !strings.HasPrefix(ranked[0].command, "p202 report ")) {
		answer.showSelection(tree, "p202 report summary", limit)
		answer.Hint = "Filter the report with --aff-campaign-id and set the requested period."
		return answer
	}
	if len(ranked) > 0 {
		answer.share = likelihoodShare(ranked)
		first := ranked[0].command
		switch {
		case ordered:
			answer.GoodMatch = true
		case needsAnOrder(first):
			answer.GoodMatch = false
		default:
			answer.GoodMatch = !said.leavesOut(first) && (answer.named || ranked[0].score >= goodScore && !onlyNamesAThing(first, terms))
		}
	}
	// "No command does this" is a refusal, so it answers only a query that
	// names the page or phrase in full, and has no confident answer or says
	// nothing else.
	if t, alone := namedNotInCLI(tree, terms); t != nil && (!answer.GoodMatch || alone && !answer.named) {
		answer.notInCLI = t
		answer.GoodMatch = false
		return answer
	}
	termSet := termSetOf(terms)
	for i, s := range candidates {
		if len(answer.Results) >= limit {
			if ask.intent != intentRead {
				break
			}
			if s.tier == 0 {
				continue
			}
		}
		c := commands[s.command]
		text := commandTextOf(c, shorts)
		s.try = tryLine(s.command, text.taskLine(terms), text.values, text.slots, terms, termSet)
		if line != "" && s.command == topic {
			s.try = line
		}
		candidates[i].try = s.try
		matched, reasons := 0, []string{}
		for _, q := range terms {
			why := text.reason(q)
			if why == "" && s.words[q] > spokenFor {
				why = fmt.Sprintf("people ask for it with %q", q)
			}
			if why == "" {
				continue
			}
			matched++
			if !containsString(reasons, why) {
				reasons = append(reasons, why)
			}
		}
		candidates[i].coverage = float64(matched) / float64(len(terms))
		if len(answer.Results) >= limit {
			break
		}
		answer.Results = append(answer.Results, searchResult{
			Effect: effectOfLine(s.command, s.try), WritesWith: commandWritesWith[s.command],
			Command:  s.command,
			Short:    c.Short,
			Score:    math.Round(s.score*100) / 100,
			Coverage: math.Round(float64(matched)/float64(len(terms))*100) / 100,
			Matched:  reasons,
			Try:      s.try,
		})
	}
	if path := collectionPath(nouns); !ordered && path != "" && !said.notToDo {
		if exact := directStep(tree, path, terms); exact.GoodMatch {
			if len(answer.Results) == 0 || answer.Results[0].Command != path {
				answer.Results = exact.Results
			}
			answer.GoodMatch, answer.named = true, true
		}
	}
	// A synonym can name the same relationship without being an
	// executable order. "Drop a pixel on the page" is a placement.
	if !ordered && !said.notToDo && ask.intent != intentRead && strings.TrimSpace(said.not) == "" &&
		(ask.verb == "rid" || ask.verb == "revoke" || (said.opens == actionDelete && ask.words["drop"])) && len(requestParts(query)) == 1 {
		action := ask
		if ask.verb != "revoke" {
			action.intent, action.verb = intentChange, "delete"
		}
		path := relatedAction(subjectWords(query), action)
		if path != "" && !said.rulesOut(path) {
			answer.showSelection(tree, path, limit)
			return answer
		}
	}
	// Discovery for groups needs the action on the requested resource,
	// even when another command lists records in that group.
	if ask.verb == "change" && !literal && !said.notToDo &&
		strings.TrimSpace(said.not) == "" && len(requestParts(query)) == 1 {
		words := subjectWords(query)
		if len(words) > 2 && (words[1] == "all" || words[1] == "every" || selectionCount(words[1])) {
			words[0], ask.verb = "update", "update"
			path, _ := recordActionCandidate(tree, strings.Join(words, " "), ask, true)
			if path == "" {
				// This resource has no generic update. A lookup helps
				// identify the records without proposing another write.
				list := collectionPath(searchTokens(strings.Join(words[2:], " ")))
				if list != "" && effectOf(list) == effectRead {
					answer.showSelection(tree, list, limit)
					answer.Hint = "Use `" + list + "` to inspect the records, then specify what to change."
					return answer
				}
			}
			answer.showSelection(tree, path, limit)
			return answer
		}
	}
	// A supported field assignment has the same target under "set",
	// "change" and "update". Keep unrelated settings in normal ranking.
	var assignment string
	if !ordered && !said.notToDo && !ask.recordAction() && valueVerbs[ask.verb] {
		assignment = fieldUpdate(tree, subjectWords(query), ask)
	}
	// Resolve a literal target before returning alternatives. Still use
	// the rankers' real scores and unknown words for the quiet-output gate.
	staged := ask.words["change"] && (ask.verb == "discard" || ask.verb == "apply" || (ask.deletion() && ask.words["staged"]))
	if !literal && !said.notToDo && (ask.recordAction() || staged || assignment != "") && (ask.single || len(requestParts(query)) == 1) {
		path, selected := assignment, false
		if assignment != "" {
			selected = singleFieldValue(query)
		} else {
			path, selected = recordActionCandidate(tree, query, ask, true)
		}
		if staged && path == "" {
			path = "p202 change discard"
			if ask.verb == "apply" {
				path = "p202 change apply"
			}
		}
		// A negative filter ("trackers with no clicks") may still identify
		// a command. It cannot confirm the order or the selected records.
		negated := strings.TrimSpace(said.not) != ""
		filter := false
		if negated && !selected && path != "" {
			words := subjectWords(query)
			// A restriction on a child ("rules that are no longer
			// active") must not redirect the request to its owner.
			filter = strings.Contains(strings.Join(words, " "), " with no ") ||
				(said.opens == actionDelete && relatedAction(words, ask) == path)
		}
		refused := path != "" && said.rulesOut(path)
		if path != "" && !refused && (!negated || filter) {
			if ordered && !filter && len(answer.Results) > 0 && !multipleRecordIDs(query, answer.Results[0].Command) && (!staged || !pluralWords(query)["change"]) {
				// The order parser also understands requests beyond record
				// selection, such as a cutoff date or a click filter.
				answer.Results = answer.Results[:1]
			} else if !selected {
				// The noun still identifies a command. Do not turn it into
				// an order or let a later verb match restore confidence.
				answer.showSelection(tree, path, limit)
				return answer
			} else if len(answer.Results) > 0 && answer.Results[0].Command == path {
				answer.Results = answer.Results[:1]
			} else {
				answer.GoodMatch, answer.named = false, false
				answer.Results = directStep(tree, path, terms).Results
			}
		}
	}

	if len(answer.Results) > 0 && !said.notToDo && strings.TrimSpace(said.not) == "" {
		first := answer.Results[0]
		// A verb and its entire command path are unambiguous even if
		// verb-first wording scores just below the learned threshold.
		pathWords := strings.Fields(strings.ReplaceAll(strings.TrimPrefix(first.Command, "p202 "), "-", " "))
		if len(pathWords) > 1 && !needsAnOrder(first.Command) && !said.rulesOut(first.Command) {
			verb := pathWords[len(pathWords)-1]
			if strings.Join(meaningfulTokens(query), " ") == strings.Join(meaningfulTokens(verb+" "+strings.Join(pathWords[:len(pathWords)-1], " ")), " ") {
				answer.GoodMatch = true
			}
		}
	}
	// A read can help identify records, but cannot perform a group update.
	if ask.verb == "update" && (ask.words["all"] || ask.words["every"]) && len(answer.Results) > 0 &&
		strings.HasSuffix(answer.Results[0].Command, " list") {
		answer.GoodMatch = false
	}
	if !answer.GoodMatch {
		answer.Hint = weakMatchHint
	}
	readFirst(&answer, ask, candidates)
	if ask.intent != intentChange && hasReportRange(query) {
		answer.GoodMatch = false
		answer.Hint = "Choose a report that accepts --time-from and --time-to, then set both dates (YYYY-MM-DD)."
		for i := range answer.Results {
			answer.Results[i].Try = ""
		}
	}
	return answer
}

// listForSeveral puts a list where the get of the same thing leads a request for
// several of them: "show clicks for campaign 4" names no click. The two share
// the words that rank them, so they trade scores.
func listForSeveral(candidates []effectCandidate, query string) {
	if len(candidates) == 0 {
		return
	}
	group, isGet := strings.CutSuffix(candidates[0].command, " get")
	name := searchTokens(group)
	words := requestWords(query)
	at := slices.Index(words, name[len(name)-1])
	if !isGet || at < 0 || !pluralWords(query)[words[at]] || at+1 < len(words) && isNumber(words[at+1]) {
		return
	}
	i := slices.IndexFunc(candidates, func(c effectCandidate) bool { return c.command == group+" list" })
	if i < 0 || candidates[i].tier != candidates[0].tier {
		return
	}
	candidates[0], candidates[i] = candidates[i], candidates[0]
	candidates[0].score, candidates[i].score = candidates[i].score, candidates[0].score
}

// showSelection keeps discovery separate from execution. Preserve the
// ranker's evidence and useful read alternatives, without suggesting an
// unrelated write or offering a runnable line for an unresolved selection.
func (a *searchAnswer) showSelection(tree commandTree, path string, limit int) {
	a.GoodMatch, a.named, a.share, a.needsSelection = false, false, 0, true
	a.Hint = weakMatchHint
	ranked := a.Results
	a.Results = []searchResult{}
	for i := range tree.Commands {
		cmd := &tree.Commands[i]
		if cmd.Path != path {
			continue
		}
		candidate := searchResult{Command: path, Short: cmd.Short, Effect: effectOf(path), Matched: []string{}}
		for _, r := range ranked {
			if r.Command == path {
				candidate = r
				candidate.Try = ""
				candidate.Effect = effectOf(path)
				break
			}
		}
		a.Results = append(a.Results, candidate)
		a.Hint = selectionHint(cmd)
		break
	}
	for _, r := range ranked {
		if len(a.Results) >= limit {
			break
		}
		if r.Command == path || (path != "" && effectOf(r.Command) != effectRead) {
			continue
		}
		r.Try = ""
		r.Effect = effectOf(r.Command)
		a.Results = append(a.Results, r)
	}
}

// selectionHint describes only the ID forms the command advertises.
func selectionHint(cmd *commandInfo) string {
	if cmd.Path == "p202 commands" {
		return "Check the available commands with `p202 commands` and specify the records to change."
	}
	if effectOf(cmd.Path) == effectRead && cmd.Path != "p202 tracker bulk-urls" {
		return "Use `" + cmd.Path + "` to inspect the records before selecting an action."
	}
	if cmd.Path == "p202 tracker bulk-urls" {
		return "This command lists tracking URLs. Check `p202 tracker bulk-urls --help` for filters before choosing which links to edit."
	}
	how := "Check the required ID for each record"
	for _, flag := range cmd.Flags {
		if flag.Name == "ids" {
			how = "Choose a record by ID or use --ids for a specific list"
			break
		}
	}
	return how + ". See `" + cmd.Path + " --help` for the accepted arguments."
}

// putNamedTaskFirst moves the command of the page or phrase the query is,
// word for word, to the front, and reports whether there is one: "Traffic
// Sources" is that page, however the words score. A command the request rules
// out is not moved: terms has lost the "can't" of "can't delete clicks".
func putNamedTaskFirst(tree commandTree, ranked *[]tableScore, terms []string, said statedRequest) bool {
	set := termSetOf(terms)
	rank := map[string]int{}
	for i, s := range *ranked {
		rank[s.command] = i
	}
	best, bestRank := "", len(*ranked)+1
	for i := range tree.Commands {
		c := &tree.Commands[i]
		if len(c.Tasks) == 0 || !searchable(c) || said.rulesOut(c.Path) {
			continue
		}
		text := &commandText{}
		taskFieldsOf(text, c.Tasks)
		if !namesAGroupExactly(text, set) {
			continue
		}
		r, ok := rank[c.Path]
		if !ok {
			r = len(*ranked)
		}
		if r < bestRank {
			best, bestRank = c.Path, r
		}
	}
	if best == "" {
		return false
	}
	out := []tableScore{{command: best}}
	if bestRank < len(*ranked) {
		out[0] = (*ranked)[bestRank]
	}
	for _, s := range *ranked {
		if s.command != best {
			out = append(out, s)
		}
	}
	*ranked = out
	return true
}

// saidInTheirText are the commands whose own text has the words, for a query
// nobody has asked anything with before ("cooldown"), those with the most of
// them first.
func saidInTheirText(tree commandTree, shorts map[string]string, words []string) []tableScore {
	var out []tableScore
	said := map[string]int{}
	for i := range tree.Commands {
		c := &tree.Commands[i]
		if !searchable(c) {
			continue
		}
		text := commandTextOf(c, shorts)
		for _, w := range words {
			if text.reason(w) != "" {
				said[c.Path]++
			}
		}
		if said[c.Path] > 0 {
			out = append(out, tableScore{command: c.Path})
		}
	}
	sort.SliceStable(out, func(i, j int) bool { return said[out[i].command] > said[out[j].command] })
	return out
}

// saidByNoCommand are the words that stand in no command's own text: a
// currency code a flag takes is not one, though nobody asked with it before.
func saidByNoCommand(tree commandTree, shorts map[string]string, words []string) []string {
	out := []string{}
	left := termSetOf(words)
	for i := range tree.Commands {
		if len(left) == 0 {
			break
		}
		if !searchable(&tree.Commands[i]) {
			continue
		}
		text := commandTextOf(&tree.Commands[i], shorts)
		for w := range left {
			if text.reason(w) != "" {
				delete(left, w)
			}
		}
	}
	for _, w := range words {
		if left[w] {
			out = append(out, w)
		}
	}
	return out
}

// putCommandNamedFirst moves first the command whose own name the query is
// ("click conversions"), and reports whether there is one.
func putCommandNamedFirst(tree commandTree, ranked *[]tableScore, query string) bool {
	raw := strings.TrimPrefix(strings.Join(strings.Fields(strings.ToLower(query)), " "), "p202 ")
	name, found := strings.Join(searchTokens(raw), " "), -1
	for i := range tree.Commands {
		c := &tree.Commands[i]
		path := strings.TrimPrefix(c.Path, "p202 ")
		if !searchable(c) || strings.Join(searchTokens(path), " ") != name {
			continue
		}
		// "Attribution journey" and "attribution journeys" are two commands, and
		// "campaign delete?" is no order.
		exact := raw == path || raw == strings.ReplaceAll(path, "-", " ")
		if exact || found < 0 && !needsAnOrder(c.Path) && !writes(c.Path) {
			found = i
		}
	}
	if found < 0 {
		return false
	}
	putFirst(ranked, tree.Commands[found].Path)
	return true
}

// putListFirst moves the list of the thing first when the query is only its
// name ("campaign", "experiments"), and reports whether it did. A name several
// things share ("postback") names none of them.
func putListFirst(tree commandTree, ranked []tableScore, terms []string) bool {
	set := termSetOf(terms)
	found := -1
	for i, s := range ranked {
		group, isList := strings.CutSuffix(strings.TrimPrefix(s.command, "p202 "), " list")
		if !isList {
			continue
		}
		words := strings.Fields(group)
		own := termSetOf(searchTokens(group + " " + thingNames[group]))
		if !hasAllWords(set, searchTokens(words[len(words)-1])) || !hasAllWords(own, terms) {
			continue
		}
		if len(words) == 1 {
			found = i
			break
		}
		if found < 0 && !sharedName(tree, group, terms) {
			found = i
		}
	}
	if found < 0 {
		return false
	}
	moveFirst(ranked, found)
	return true
}

func hasAllWords(set map[string]bool, words []string) bool {
	for _, w := range words {
		if !set[w] {
			return false
		}
	}
	return true
}

// sharedName reports whether a command outside the group has all the words in
// its last name.
func sharedName(tree commandTree, group string, terms []string) bool {
	for i := range tree.Commands {
		path := strings.TrimPrefix(tree.Commands[i].Path, "p202 ")
		if path == group || strings.HasPrefix(path, group+" ") {
			continue
		}
		last := path[strings.LastIndexByte(path, ' ')+1:]
		if hasAllWords(termSetOf(searchTokens(last)), terms) {
			return true
		}
	}
	return false
}

// namedNotInCLI is the page or task no command does that the query names,
// nil when it names none. A name of one word is named only by that word
// alone: "help me find losing keywords" is not about the Help page. Alone is
// that the query says nothing else.
func namedNotInCLI(tree commandTree, terms []string) (task *taskInfo, alone bool) {
	set := termSetOf(terms)
	delete(set, "page")
	for i := range tree.NotInCLI {
		text := &commandText{}
		taskFieldsOf(text, tree.NotInCLI[i:i+1])
		for _, g := range text.groups {
			alone := len(termSetOf(g.tokens)) == len(set)
			if coveredBy(g.tokens, set) && (alone || len(g.tokens) > 1 && saidTogether(terms, termSetOf(g.tokens))) {
				return &tree.NotInCLI[i], alone
			}
		}
	}
	return nil, false
}

// saidTogether reports whether the words stand side by side in the terms, in
// any order: "Prosper202 1.9.77 before the last upgrade" does not ask to
// upgrade Prosper202.
func saidTogether(terms []string, words map[string]bool) bool {
	for i := 0; i+len(words) <= len(terms); i++ {
		if !slices.ContainsFunc(terms[i:i+len(words)], func(t string) bool { return !words[t] }) {
			return true
		}
	}
	return false
}

// likelihoodShare is the first result's share of the likelihood, by the
// model's own reading of the scores. Two commands that answer a request
// equally well split it.
func likelihoodShare(ranked []tableScore) float64 {
	sum := 0.0
	for _, s := range ranked {
		sum += math.Exp(s.score - ranked[0].score)
	}
	return 1 / sum
}

// quietRefusal is why --quiet does not print the first result, or "": a
// wrong first result matches the words too, so good_match is not enough.
func quietRefusal(a searchAnswer) string {
	switch {
	case len(a.Results) == 0:
		return "nothing matched"
	case !a.GoodMatch:
		return "the first result is a weak match"
	case len(a.UnknownTerms) > 0:
		return "no command mentions " + strings.Join(a.UnknownTerms, ", ")
	case !a.named && a.share < quietShare:
		return "the first results are too close to call"
	}
	return ""
}

// searchError is the failure for a search that has no answer to hand back:
// nothing matched, or the query names a page no command does.
func searchError(a searchAnswer) error {
	if t := a.notInCLI; t != nil {
		if len(t.UIPages) > 0 {
			return validationError("No p202 command does what the web UI's %q page does: %s.", t.UIPages[0], t.Instead).WithHint("%s", t.Hint)
		}
		return validationError("No p202 command for %q: %s.", a.Query, t.Instead).WithHint("%s", t.Hint)
	}
	if len(a.UnknownTerms) > 0 {
		return validationError("No command matches %q: no command mentions %s.", a.Query, strings.Join(a.UnknownTerms, ", ")).
			WithHint("Read `p202 commands --brief` (every command on one line, with the web UI page it does) and choose, or describe the task in other words.")
	}
	return validationError("No command matches %q.", a.Query).
		WithHint("Read `p202 commands --brief` (every command on one line, with the web UI page it does) and choose, or describe the task in other words.")
}

// quietWeakError is --quiet's answer when the first result is not a
// confident one: --quiet prints command paths alone, so a script that takes
// its first line would run a guess.
func quietWeakError(a searchAnswer, why string) error {
	var names []string
	for _, r := range a.Results {
		names = append(names, fmt.Sprintf("`%s` (%s)", r.Command, r.Short))
	}
	return validationError("No confident match for %q (%s); --quiet prints a command only for one.", a.Query, why).
		WithHint("The candidates: %s. Run it without --quiet (or with --json) to see what each matched, or read `p202 commands --brief` and choose.", strings.Join(names, "; "))
}

var searchCmd = &cobra.Command{
	Use:   "search <what you want to do>",
	Short: "Find the command for a task: ranks commands by your words, or by a UI page's name (offline)",
	Long: "Ranks every command for your words with a small table built into this program:\n" +
		"for each word people use, how strongly it speaks for or against each command,\n" +
		"learned from thousands of ways of asking. A web UI page's own name (\"Spy\",\n" +
		"\"Update CPC\") finds the command that does the same. Lists the best matches (5 by\n" +
		"default), best first, each with why it matched, the share of your words it matched\n" +
		"(coverage) and a command line to try. Say what you want in your own words:\n" +
		"\"who are my best customers\" finds ltv customers. No server is contacted and\n" +
		"nothing you type is kept.\n\n" +
		"The action you ask for counts: a request that adds a thing, or says not to do\n" +
		"something, moves the commands that do the opposite down. A command that deletes,\n" +
		"stops or replaces something is a confident answer only for an order whose every\n" +
		"word search understands: \"delete tracker 9\", not \"should I delete it\", \"delete\n" +
		"the tracker's cost\" or \"delete all but tracker 9\". It reads words, not meaning,\n" +
		"and can misread one.\n\n" +
		"good_match says whether the first is a confident answer; a table says so above the\n" +
		"list when it is not. Words no command knows are listed above the results\n" +
		"(unknown_terms in JSON), and misspellings are not corrected. --quiet prints that\n" +
		"first command alone, and asks more before it does, for a script to use:\n" +
		"a confident answer, every word a known one, and no other command as likely (unless\n" +
		"your words are a page's or a task's own name). Otherwise it exits 1 with the\n" +
		"candidates in its hint. Without --quiet it fails (exit 1) only when nothing\n" +
		"matches, or when the words name a web UI page no command does, and then it says\n" +
		"where that is done instead.\n\n" +
		"Each result says its effect: read, write or destructive (deletes, merges, rotates\n" +
		"or applies a staged change). A request that asks to read (show, list, which, is\n" +
		"...) gets the commands that only read first, as a ranking of their own; a\n" +
		"destructive command comes last unless the request names its act (delete, merge)\n" +
		"or is its task's phrase word for word. intent in JSON says how the request was\n" +
		"read. A request of several tasks (\"list the staged changes, then apply the\n" +
		"first one\") is also answered part by part, under steps. A part that deletes,\n" +
		"stops, replaces or spends is sure only when every other part is understood and\n" +
		"names a thing.\n\n" +
		"The first result is not always right: check it with --help. An agent that can\n" +
		"afford the catalog still does well to read `p202 commands --brief`.",
	Example: "  p202 search breakdown by browser\n  p202 search realtime traffic\n  p202 search dead links --json\n  p202 search undo url change",
	Args: func(cmd *cobra.Command, args []string) error {
		if len(searchQueryTerms(args)) == 0 {
			return validationError("search needs words that describe the task").
				WithHint("Say what you want to do, e.g. `p202 search clicks per campaign`; `p202 commands` lists every command.")
		}
		return nil
	},
	RunE: func(cmd *cobra.Command, args []string) error {
		limit, _ := cmd.Flags().GetInt("limit")
		if limit < 1 {
			return validationError("--limit must be at least 1, got %d", limit).WithHint("The default is %d.", defaultSearchLimit)
		}
		if csvOutput {
			return validationError("p202 search has no CSV form").WithHint("Use --json, or --quiet for command paths only.")
		}
		answer := runSearch(buildCommandTree(cmd.Root()), args, limit)
		if answer.notInCLI != nil || len(answer.Results) == 0 {
			return searchError(answer)
		}
		if quietOutput && !jsonOutput && !ndjsonOutput {
			if why := quietRefusal(answer); why != "" {
				return quietWeakError(answer, why)
			}
		}
		return writeSearchAnswer(os.Stdout, answer)
	},
}

func writeSearchAnswer(w io.Writer, a searchAnswer) error {
	switch {
	case jsonOutput || ndjsonOutput:
		return writeJSONNoEscape(w, a)
	case quietOutput:
		// good_match vouches for the first result only. --quiet printed
		// every candidate, so a confident answer came with four guesses
		// under it, one path a line, as alike as the answer to a script
		// reading the lines; the rest are what --json and the table list.
		if len(a.Results) > 0 {
			fmt.Fprintln(w, a.Results[0].Command)
		}
		return nil
	}
	if len(a.UnknownTerms) > 0 {
		fmt.Fprintf(w, "No command mentions: %s.\n", strings.Join(a.UnknownTerms, ", "))
	}
	if !a.GoodMatch {
		fmt.Fprintf(w, "No confident match for %q; the closest:\n\n", a.Query)
		defer fmt.Fprintln(w, "\n"+a.Hint)
	}
	writeSearchResults(w, a.Results, "")
	for _, step := range a.Steps {
		sure := ""
		if !step.GoodMatch && len(step.Results) > 0 && requiresExplicitOrder(step.Results[0]) {
			sure = " (not a confident match)"
		}
		fmt.Fprintf(w, "\n%q%s:\n", step.Part, sure)
		if step.NotInCLI != "" {
			fmt.Fprintf(w, "    no command: %s\n", step.NotInCLI)
		}
		writeSearchResults(w, step.Results, "    ")
	}
	return nil
}

func writeSearchResults(w io.Writer, results []searchResult, indent string) {
	for _, r := range results {
		fmt.Fprintf(w, "%s%s — %s\n", indent, r.Command, r.Short)
		effect := string(r.Effect)
		if len(r.WritesWith) > 0 {
			effect += " (writes with " + strings.Join(r.WritesWith, ", ") + ")"
		}
		fmt.Fprintf(w, "%s    effect: %s\n", indent, effect)
		if len(r.Matched) != 0 {
			fmt.Fprintf(w, "%s    matched: %s\n", indent, strings.Join(r.Matched, "; "))
		}
		if r.Try != "" {
			fmt.Fprintf(w, "%s    try: %s\n", indent, r.Try)
		}
	}
}

func init() {
	searchCmd.Flags().Int("limit", defaultSearchLimit, "Most results to show")
	rootCmd.AddCommand(searchCmd)
}
