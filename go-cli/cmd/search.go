package cmd

import (
	"fmt"
	"io"
	"math"
	"os"
	"regexp"
	"slices"
	"strings"
	"unicode"

	"github.com/spf13/cobra"
)

// `p202 search <words>` finds the command for a task: an offline index over
// the same records `p202 commands --json` prints, ranked by search_rank.go.
// Like Cloudflare's `cf cli search` it hands back candidates, best first,
// for the caller to check with --help or --dry-run; unlike it, each carries
// how much of the query it matched, and good_match says whether the first
// is a confident answer.

const (
	// confidentCoverage is the share of the query's words the first result
	// must match to be a confident answer. On 137 development queries (the
	// UI's page names, ways of asking for Spy, the agent-eval asks, phrasings
	// written before tuning, typos, the queries search_test pins) 90 first
	// results reach it and 84 of those are right; 30 right answers fall below
	// it, which is why it is a flag and not a refusal. Sets sealed until
	// measured hold it less well: 13 right of 19 on 30 phrasings, 24 of 30 on
	// 36 tasks an agent phrased, where 2 of the 4 tasks the CLI cannot do
	// also reached it. The
	// score says little: fusion scores by rank, and the median right and
	// wrong first results score 0.0328 and 0.0325. Requiring the first to
	// beat the runner-up's coverage kept 35 of the 92: many right answers tie
	// with a neighbour that also matches every word.
	confidentCoverage  = 0.75
	defaultSearchLimit = 5
	// quietLead is the lead over the next command, in either ranker, --quiet
	// wants of the first result; measured in search_rank.go's header.
	quietLead = 1.25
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
	{"delete", "remove"},
	// "set up" is the compound below: setting a thing up is making one.
	{"create", "add", "new", "set up"},
	// "change my timezone", "edit a campaign": the words people use for an
	// update. "change" is also the staged-changes command's name, which a
	// direct match still ranks above a synonym.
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
// "time" alone matched every command with a --time-from flag. The pair is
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
	// "get" alone names the commands that show one record.
	{"get", "rid"}: "delete",
}

// searchSameWords are a second name the web UI has for a thing the commands
// name: one word in the query and in every indexed text, so that no command
// gains on its neighbours by a phrase that says the UI's name.
var searchSameWords = map[string]string{
	"redirector": "rotator",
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

// searchTokens splits text into lower-case, stemmed words, with compounds
// joined and a second name folded into the first.
func searchTokens(text string) []string {
	fields := strings.FieldsFunc(strings.ToLower(text), func(r rune) bool {
		return !unicode.IsLetter(r) && !unicode.IsDigit(r)
	})
	stems := make([]string, len(fields))
	for i, f := range fields {
		stems[i] = stemWord(f)
		if same, ok := searchSameWords[stems[i]]; ok {
			stems[i] = same
		}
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
		if len(t) < 2 || searchStopwordSet[t] || seen[t] {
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
	terms, _ := parseSearchQuery(words)
	return terms
}

// groupingCues ask for a breakdown ("clicks per campaign", "stats by
// country") without naming it; they add groupingTerm as a bonus word.
var groupingCues = map[string]bool{"per": true, "by": true, "grouped": true}

const groupingTerm = "breakdown"

// parseSearchQuery returns the words searched for and whether the query
// asked for a grouping.
func parseSearchQuery(words []string) ([]string, bool) {
	query := strings.Join(words, " ")
	terms := meaningfulTokens(query)
	return terms, asksForAGrouping(query) && !containsString(terms, groupingTerm)
}

func asksForAGrouping(text string) bool {
	return slices.ContainsFunc(searchTokens(text), func(t string) bool { return groupingCues[t] })
}

// plainWords is text's words as written, lower case, one space apart.
func plainWords(text string) string {
	return strings.Join(strings.FieldsFunc(strings.ToLower(text), func(r rune) bool {
		return !unicode.IsLetter(r) && !unicode.IsDigit(r)
	}), " ")
}

// commandNamed is the command the query names: by its path as written
// (`attribution journeys` and `attribution journey` are two), or by the path's
// words in any order, with a synonym for the verb: "remove a goal" is `goal
// delete`. The group above may go unsaid ("rename a company" for `ltv company
// update`) when no other group has the thing. "" when it names none.
func commandNamed(tree commandTree, query string, terms []string) string {
	written := "p202 " + strings.TrimPrefix(plainWords(query), "p202 ")
	said := saidWords{plain: map[string]bool{}, plural: map[string]bool{}}
	for _, t := range terms {
		if strings.Trim(t, "0123456789") != "" {
			said.plain[t] = true
		}
	}
	// The pages call `aff-network` a category and `ppc-network` a traffic source.
	if said.plain["category"] {
		delete(said.plain, "category")
		said.plain["aff"], said.plain["network"] = true, true
	}
	if trafficSource.MatchString(plainWords(query)) && !said.plain["owner"] { // traffic-source-owners
		delete(said.plain, "traffic")
		delete(said.plain, "source")
		said.plain["ppc"] = true
		if !said.plain["account"] {
			said.plain["network"] = true
		}
	}
	more := false
	for _, w := range strings.Fields(askingFor.ReplaceAllString(plainWords(query), "$1$2")) {
		if stemWord(w) != w {
			said.plural[searchTokens(w)[0]] = true
		}
		more = more || searchStopwordSet[stemWord(w)] && !fillers[w] || w == "s"
	}
	if len(terms) > 0 {
		said.first = terms[0]
	}
	if m := beforeFrom.FindStringSubmatch(plainWords(query)); m != nil {
		said.from = stemWord(m[1])
		if said.from == "source" || said.from == "category" {
			said.from = "network"
		}
	}
	groups := map[string]map[string]bool{}
	for _, c := range tree.Commands {
		segments := strings.Fields(c.Path)
		words := searchTokens(strings.Join(segments[1:], " "))
		for _, w := range words[:len(words)-1] {
			if groups[w] == nil {
				groups[w] = map[string]bool{}
			}
			groups[w][segments[1]] = true
		}
	}
	var exact, others []string
	for _, c := range tree.Commands {
		if !c.Runnable {
			continue
		}
		if plainWords(c.Path) == written {
			return c.Path
		}
		if more {
			continue
		}
		segments := strings.Fields(c.Path)[1:]
		switch {
		case said.all(segments, false):
			exact = append(exact, c.Path)
		case said.all(segments, true):
			others = append(others, c.Path)
		case ofOneGroup(segments[1:], groups) && said.all(segments[1:], true):
			others = append(others, c.Path)
		}
	}
	for _, commands := range [][]string{exact, others} {
		if len(commands) > 0 {
			if len(commands) == 1 {
				return commands[0]
			}
			break
		}
	}
	return ""
}

// fillers say no more than the command's words beside them do. The rest do:
// "delete a campaign and its goal", "users by role", "a campaign's goals" and
// "did my campaign change" name no command.
var fillers = termSetOf([]string{"a", "an", "the", "my", "our", "all", "every", "each", "some", "me", "us", "please", "to", "from", "on", "p202"})

// askingFor is what says nothing more: how a request opens, the "of" of "get
// rid of", and the "and" of "campaigns 41 and 42".
var askingFor = regexp.MustCompile(`( \d+) and\b|(\brid) of\b|^(?:(?:please|let s|help me|how to|how (?:do|can) (?:i|we)|(?:can|could|would|will) you|(?:i|we) (?:want|need|would like) to) )+`)

var trafficSource = regexp.MustCompile(`\btraffic sources?\b`)

// beforeFrom is the thing taken from another: "delete a rule from a rotator".
var beforeFrom = regexp.MustCompile(`([a-z]+)(?: \d+)* from\b`)

// ofOneGroup reports whether the segments below a group say what they act on,
// and in no other group's words: "show postbacks" can be `app postbacks list`
// or a conversion's, "delete a list" and "run a sync" say too little.
func ofOneGroup(segments []string, groups map[string]map[string]bool) bool {
	words := searchTokens(strings.Join(segments, " "))
	if len(words) < 2 {
		return false
	}
	things := words[:len(words)-1]
	if endsInPlural(segments) { // set-rules
		things = words[1:]
	}
	return slices.ContainsFunc(things, func(w string) bool { return len(groups[w]) <= 1 })
}

func endsInPlural(segments []string) bool {
	last := segments[len(segments)-1]
	ending := last[strings.LastIndexByte(last, '-')+1:]
	return stemWord(ending) != ending
}

// saidWords are a query's words, those of them said as a plural, the first, and
// the one before "from".
type saidWords struct {
	plain, plural map[string]bool
	first, from   string
}

// all reports whether the words said are those of the path's segments and no
// others; with synonyms, another word for the last, a verb: "show" lists
// several and gets one. A verb is not said as a plural ("campaign changes"),
// and a plural that ends the path is: `conversion uploads` uploads nothing.
func (said saidWords) all(segments []string, synonyms bool) bool {
	words := searchTokens(strings.Join(segments, " "))
	if len(words) < 2 || len(words) != len(said.plain) {
		return false
	}
	verb := words[len(words)-1]
	if verb == "delete" && said.from != "" && said.from != words[len(words)-2] {
		return false // `rotator rule-delete` deletes a rule from a rotator, not the reverse
	}
	for _, w := range words[:len(words)-1] {
		if !said.plain[w] {
			return false
		}
	}
	if said.plain[verb] {
		return said.plural[verb] == endsInPlural(segments) && (verb != "show" && verb != "get" || !said.several() || slices.ContainsFunc(segments, func(s string) bool { return endsInPlural([]string{s}) }))
	}
	if !synonyms {
		return false
	}
	shows := said.plain["show"] || said.plain["get"] || said.plain["view"] || said.plain["display"]
	switch {
	case verb == "list":
		return said.several() && shows
	case verb == "get":
		return !said.several() && shows
	case verb == "create" && said.several() && said.plain["new"]:
		return false // "new conversions" are ones there are
	case verb == "update" && said.plain["rename"]:
		return true
	case verb == "create" || verb == "add" || verb == "update" || removalNames[verb]:
		return slices.ContainsFunc(searchSynonyms[verb], func(s string) bool {
			// "Set a goal" may be a new one, and "campaign changes" is a noun.
			return s != "set" && said.first == s && (removalNames[verb] || !said.plural[s])
		})
	}
	return false
}

func (said saidWords) several() bool { return len(said.plural) > 0 }

// creatable is something a create command makes, as its words.
type creatable struct {
	words   []string
	command string // "" when two commands make it
}

// creatableThings are what the create commands make: by the command's name
// (`text-ad create`) and by its tasks ("add a traffic source").
func creatableThings(tree commandTree) []creatable {
	var things []creatable
	add := func(command string, words []string) {
		if len(words) == 0 {
			return
		}
		for i, t := range things {
			if slices.Equal(t.words, words) {
				if t.command != command {
					things[i].command = ""
				}
				return
			}
		}
		things = append(things, creatable{words, command})
	}
	for _, c := range tree.Commands {
		names := strings.Fields(c.Path)
		thing, dashed := strings.CutSuffix(names[len(names)-1], "-create")
		if !dashed && (thing == "create" || strings.HasPrefix(thing, "create-")) {
			thing, dashed = names[len(names)-2], true
		}
		if !c.Runnable || !dashed {
			continue
		}
		add(c.Path, searchTokens(thing))
		for _, task := range c.Tasks {
			for _, phrase := range task.Phrases {
				if words := searchTokens(phrase); len(words) > 0 && (words[0] == "add" || words[0] == "new") {
					add(c.Path, withoutLeading(words[1:], indefiniteWords))
				}
			}
		}
	}
	return things
}

var (
	// createVerbs ask for a new thing with or without "a"; makeVerbs are no
	// synonyms of create ("which campaigns make money"), and needVerbs ask when
	// the asker is their subject ("I need a redirector", not "do I need a
	// redirector") and "a" follows.
	createVerbs     = termSetOf([]string{"create", "add", "new", "another", "set up", "make", "build"})
	makeVerbs       = termSetOf([]string{"make", "build"})
	needVerbs       = termSetOf([]string{"need", "want"})
	askers          = termSetOf([]string{"i", "we", "please"})
	leadIns         = termSetOf([]string{"let", "help", "now", "also", "s", "ll"})
	indefiniteWords = termSetOf([]string{"a", "an", "another", "new", "two", "three", "several", "more", "one"})
	// thingEnds may follow the thing asked for. A noun may not: "I need a
	// campaign report" asks for no campaign.
	thingEnds = termSetOf([]string{"for", "with", "without", "that", "which", "where", "whose", "to", "so", "and", "called", "named",
		"on", "in", "at", "using", "please", "today", "now", "when", "before"})
	// "I want a goal to pay 5 dollars", "a campaign by name" and "a campaign and
	// its clicks" are about one there is.
	ofOneThereIs = termSetOf([]string{"to", "and", "in", "on", "at"})
	sentenceEnds = regexp.MustCompile(`[.!?]\s+\S`)
	// into, after "add a landing page", puts one there is somewhere.
	into = termSetOf([]string{"to", "in", "on"})
)

func withoutLeading(words []string, drop map[string]bool) []string {
	for len(words) > 0 && drop[words[0]] {
		words = words[1:]
	}
	return words
}

// newThingAsked reads a query of which a part begins by asking for a new thing
// ("could you make a geo redirector that ...", "new client, new redirector").
// It returns the command that makes the thing, or "", and the words to search
// for: "make a" and "I need a" read as "create". The verb comes first, but for
// words that carry no meaning; then the thing, after at most one other word.
// "New conversions by country" are ones there are.
// Several sentences tell what the thing is for, which can be another command's
// task ("this offer loses money. Set up a redirector to the one that earns").
func newThingAsked(words []string, things []creatable) (string, []string) {
	query := strings.Join(words, " ")
	if sentenceEnds.MatchString(query) {
		return "", words
	}
	parts := strings.FieldsFunc(query, func(r rune) bool { return strings.ContainsRune(",;:.!?()\"“”", r) })
	for i, part := range parts {
		tokens := searchTokens(part)
		verb := slices.IndexFunc(tokens, func(t string) bool { return createVerbs[t] || (!searchStopwordSet[t] && !leadIns[t]) })
		needs := false
		if verb < 0 || !createVerbs[tokens[verb]] || tokens[verb] == "new" || tokens[verb] == "another" {
			if v := slices.IndexFunc(tokens, func(t string) bool { return !askers[t] }); v >= 0 && needVerbs[tokens[v]] {
				verb, needs = v, true
			}
		}
		if verb < 0 || (!needs && !createVerbs[tokens[verb]]) {
			continue
		}
		rest := withoutLeading(tokens[verb+1:], termSetOf([]string{"me", "us"}))
		named := withoutLeading(rest, indefiniteWords)
		if needs && (len(named) == len(rest) || slices.ContainsFunc(rest, asksToRemove)) {
			continue
		}
		several := func(thing creatable) bool {
			return slices.ContainsFunc(strings.Fields(plainWords(part)), func(w string) bool {
				t := searchTokens(w)
				return stemWord(w) != w && t[0] == thing.words[len(thing.words)-1]
			})
		}
		for _, thing := range things {
			for skip := 0; skip <= 1 && skip+len(thing.words) <= len(named); skip++ {
				after := named[skip+len(thing.words):]
				if !slices.Equal(named[skip:skip+len(thing.words)], thing.words) || (len(after) > 0 && !thingEnds[after[0]]) ||
					(needs && len(after) > 0 && ofOneThereIs[after[0]]) ||
					(tokens[verb] == "add" && len(after) > 0 && into[after[0]]) ||
					(tokens[verb] == "new" && several(thing)) {
					continue
				}
				if needs || makeVerbs[tokens[verb]] {
					parts[i] = "create " + strings.Join(named, " ")
				}
				return thing.command, parts
			}
		}
	}
	return "", words
}

type searchResult struct {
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
	Query string   `json:"query"`
	Terms []string `json:"terms"`
	// UnknownTerms are the query's words no command's text has, as written,
	// as a synonym or as the start of a word: the commands lack the thing or
	// call it something else ("approve" where they say apply), or, from a
	// person, it is a typo. Not a verdict: on 40 tasks an agent phrased, it
	// named a word in 6 the CLI does under another name and in none of the 4
	// it does not do.
	UnknownTerms []string `json:"unknown_terms"`
	GoodMatch    bool     `json:"good_match"`
	// Hint is the next step when the first result is not a confident answer.
	// A table prints it below the list; an agent gets JSON, so it is here too,
	// or an agent holding weak candidates is never pointed at the catalog.
	Hint    string         `json:"hint,omitempty"`
	Results []searchResult `json:"results"`

	// notInCLI is the UI page (or task) no command does, when the query
	// names it.
	notInCLI *taskInfo
	// lead is the first result's score over the next command's in the ranker
	// that separates them most; named, that the query is its page or phrase.
	lead  float64
	named bool
	// doubt is why the first result is no confident answer although it
	// matches the query's words.
	doubt string
	// elsewhere is the web UI's name for a thing (searchSameWords) that the
	// query says and the first result's name does not: "make landing page 5 the
	// default for redirector 9" is all in `report breakdown`'s flags.
	elsewhere string
	// ungrouped is a query with the words of a grouping ("clicks by campaign")
	// that does not ask for one ("a campaign and its clicks").
	ungrouped bool
}

func runSearch(tree commandTree, words []string, limit int) searchAnswer {
	creates, read := newThingAsked(words, creatableThings(tree))
	terms, grouping := parseSearchQuery(read)
	answer := searchAnswer{Query: strings.Join(words, " "), Terms: terms, UnknownTerms: []string{}, Results: []searchResult{}}
	if len(terms) == 0 {
		return answer
	}
	summed, bm25f := buildSummedCorpus(tree), buildBM25FCorpus(tree)
	terms, answer.UnknownTerms = foldTerms(bm25f, terms)
	answer.Terms = terms
	bySummed, byBM25F := rankSummed(summed, terms, grouping), rankBM25F(bm25f, terms, grouping)
	fused := fuseRankings(bySummed, byBM25F, terms)
	docs := map[string]*rankDoc{}
	for i := range bm25f.docs {
		docs[bm25f.docs[i].key] = &bm25f.docs[i]
	}
	// "No command does this" is a refusal, so it answers only a query that
	// names the page or phrase in full: "is the server up" reached the
	// upgrade entry through a synonym (server → install upgrade) and a prefix
	// (up → upgrade), and was told the CLI cannot do what `system health`
	// does.
	if len(fused) > 0 && fused[0].notInCLI != nil && namesAGroup(docs[fused[0].key], termSetOf(terms)) {
		answer.notInCLI = fused[0].notInCLI
		return answer
	}
	// A command's own name is that command, whatever else has the same words.
	named := commandNamed(tree, strings.Join(read, " "), terms)
	if named != "" {
		fused = withFirst(fused, named, slices.Concat(byBM25F, bySummed), len(terms))
	}
	// So is the command that makes the new thing asked for, whatever the rest of
	// the query says about it.
	if creates != "" && named == "" {
		fused = withFirst(fused, creates, slices.Concat(byBM25F, bySummed), len(terms))
	}
	if named == "" && len(fused) > 1 && fused[0].cmd != nil && fused[1].cmd != nil &&
		renamesAnother(fused[0].cmd, answer.Query, terms) && !renamesAnother(fused[1].cmd, answer.Query, terms) {
		fused[0], fused[1] = fused[1], fused[0]
	}
	for _, f := range fused {
		if f.notInCLI != nil || f.cmd == nil {
			continue // a page with no command is an answer only when it is the best one
		}
		answer.Results = append(answer.Results, searchResult{
			Command:  f.key,
			Short:    f.cmd.Short,
			Score:    math.Round(f.fused*1e4) / 1e4,
			Coverage: math.Round(f.coverage*100) / 100,
			Matched:  matchedReasons(bm25f, docs[f.key], terms),
			Try:      f.try,
		})
		if len(answer.Results) == limit {
			break
		}
	}
	if len(answer.Results) > 0 {
		first := answer.Results[0].Command
		answer.lead = math.Max(leadOver(bySummed, first), leadOver(byBM25F, first))
		answer.named = first == creates || first == named || namesAGroupExactly(docs[first], termSetOf(terms))
		answer.ungrouped = answer.named && !asksForAGrouping(answer.Query) && namesOnlyGroupings(docs[first], terms) &&
			first != creates && first != named
		switch {
		case replacesAll(first, answer.Query):
			answer.doubt = "the first replaces every one there is"
		case strings.HasSuffix(first, "update") && slices.Contains(strings.Fields(plainWords(answer.Query)), "changes"):
			answer.doubt = "the query asks what changed, and the first changes something"
		case answer.named:
		case removesSomething(first) && len(terms) == 1 && isRemovalWord(terms[0]):
			answer.doubt = "the query does not say what to remove"
		case removesSomething(first) && !asksFor(docs[first].cmd, words):
			answer.doubt = "the first removes something, which the query does not ask for"
		case removesSomething(first) && !namesWhatItRemoves(docs[first].cmd, terms):
			answer.doubt = "the first does not say it removes that"
		case wantsARemoval(answer.Query) && removesNothing(docs[first].cmd):
			answer.doubt = "the query asks to remove something, which the first does not"
		case undoesAnother(docs[first].cmd, termSetOf(terms)):
			answer.doubt = "the first undoes something else"
		case renamesAnother(docs[first].cmd, answer.Query, terms):
			answer.doubt = "the first renames something else"
		case groupsByAnother(bm25f, docs[first], answer.Query):
			answer.doubt = "the first does not say it groups by that"
		}
		for said, thing := range searchSameWords {
			if !answer.named && slices.ContainsFunc(strings.Fields(plainWords(answer.Query)), func(w string) bool { return stemWord(w) == said }) &&
				!slices.Contains(searchTokens(first), thing) {
				answer.elsewhere = said
			}
		}
		answer.GoodMatch = first == named || answer.Results[0].Coverage >= confidentCoverage && answer.doubt == ""
	}
	if !answer.GoodMatch {
		answer.Hint = weakMatchHint
		if answer.doubt != "" {
			answer.Hint = strings.ToUpper(answer.doubt[:1]) + answer.doubt[1:] + ". " + weakMatchHint
		}
	}
	return answer
}

var (
	// removalNames are the words by which a command's name says that it takes
	// something away.
	removalNames = termSetOf([]string{"delete", "remove", "erase", "revoke", "discard", "clear", "archive", "reset", "merge", "undo", "uninstall"})
	// removalStems are how a query asks for any removal ("delete", "deleting").
	removalStems = []string{"delet", "remov", "eras", "revok", "discard", "clear", "archiv", "drop", "purg", "wip", "forget", "cancel", "clean"}
	// notRemovalVerbs open a removal's help or phrases and ask for none.
	notRemovalVerbs = termSetOf([]string{"preview", "schedule"})
	// refusals turn a removal word into the opposite ("do not delete").
	refusals = termSetOf([]string{"cannot", "cant", "not", "t", "dont", "never", "without", "avoid", "prevent", "restore", "recover"})
)

// removesSomething reads the last word of a command's path. A removal's help
// has the words of a harmless ask (what --dry-run previews, how many --ids
// takes): "preview my rotator rules" matched `rotator rule-delete` in full.
func removesSomething(path string) bool {
	return slices.ContainsFunc(lastPathWords(path), func(t string) bool { return removalNames[t] })
}

func lastPathWords(path string) []string {
	return searchTokens(path[strings.LastIndexByte(path, ' ')+1:])
}

// withFirst moves a command to the front, from the rankings when it is not
// among those fused.
func withFirst(fused []fusedCommand, key string, ranked []rankedCommand, terms int) []fusedCommand {
	if i := slices.IndexFunc(fused, func(f fusedCommand) bool { return f.key == key }); i >= 0 {
		first := fused[i]
		return slices.Insert(slices.Delete(fused, i, i+1), 0, first)
	}
	for _, r := range ranked {
		if r.key == key {
			return slices.Insert(fused, 0, fusedCommand{rankedCommand: r, coverage: float64(len(r.terms)) / float64(terms)})
		}
	}
	return fused
}

// wantsARemoval reports whether the first word of text that carries a meaning
// asks for a removal ("drop a pixel" does not), or something is wanted removed.
func wantsARemoval(text string) bool {
	words := meaningfulTokens(text)
	return len(words) > 0 && isRemovalWord(words[0]) && (words[0] != "drop" || slices.Contains(searchTokens(text), "from")) || wantsItRemoved(searchTokens(text))
}

// wantsItRemoved reads "I need a goal deleted".
func wantsItRemoved(tokens []string) bool {
	i := slices.IndexFunc(tokens, func(t string) bool { return !askers[t] })
	return i >= 0 && needVerbs[tokens[i]] && slices.ContainsFunc(tokens[i:], asksToRemove)
}

func isRemovalWord(t string) bool {
	return !strings.HasSuffix(t, "ed") && asksToRemove(t)
}

// asksToRemove takes "deleted" too: "I need a goal deleted".
func asksToRemove(t string) bool {
	return slices.ContainsFunc(removalStems, func(stem string) bool { return strings.HasPrefix(t, stem) })
}

// removesNothing reports whether neither the command's name nor its help nor a
// phrase of its tasks has a word for a removal.
func removesNothing(c *commandInfo) bool {
	text := c.Path + " " + c.Short
	for _, task := range c.Tasks {
		text += " " + strings.Join(task.Phrases, " ")
	}
	return !removesSomething(c.Path) && !slices.ContainsFunc(searchTokens(text), isRemovalWord)
}

// questionWords open a question, which asks for no removal: "should i delete a
// campaign".
var questionWords = termSetOf([]string{"did", "do", "does", "is", "are", "was", "were", "has", "have", "should", "what", "which", "why", "when", "who"})

// asksFor reports whether the query's words, as typed, ask for this removal:
// with a word for any removal, or with the verb the command's own name, help
// or phrases open with ("stop a campaign paying for a goal", "clean up my test
// clicks"). "Archived experiments" describes, and asks for none.
func asksFor(removal *commandInfo, words []string) bool {
	verbs := map[string]bool{}
	for _, t := range lastPathWords(removal.Path) {
		if removalNames[t] {
			verbs[t] = true
			for _, s := range searchSynonyms[t] {
				verbs[s] = true
			}
		}
	}
	openings := []string{removal.Short}
	for _, task := range removal.Tasks {
		openings = append(openings, task.Phrases...)
	}
	for _, opening := range openings {
		if first := searchTokens(opening); len(first) > 0 && !notRemovalVerbs[first[0]] {
			verbs[first[0]] = true
		}
	}
	tokens := searchTokens(strings.Join(words, " "))
	if first, _, _ := strings.Cut(plainWords(strings.Join(words, " ")), " "); questionWords[first] {
		return false // "should i delete a campaign"
	}
	verbs["roll"] = verbs["rollback"] // "roll back an upload"
	asked := wantsItRemoved(tokens)
	for _, t := range tokens {
		if refusals[t] {
			return false
		}
		asked = asked || verbs[t] || isRemovalWord(t)
	}
	return asked
}

// namesWhatItRemoves reports whether the command's name, help or tasks have a
// word of what the query wants removed: "delete a run" matched `click delete` by
// its --dry-run.
func namesWhatItRemoves(c *commandInfo, terms []string) bool {
	text := c.Path + " " + c.Short
	for _, task := range c.Tasks {
		text += " " + strings.Join(task.Phrases, " ")
	}
	has := termSetOf(meaningfulTokens(text))
	return !slices.ContainsFunc(terms, func(t string) bool {
		return !has[t] && !asksToRemove(t) && t != "roll" && t != "back" && strings.Trim(t, "0123456789") != "" && !slices.ContainsFunc(searchSynonyms[t], func(s string) bool { return has[s] })
	})
}

// replacesAll reports whether the command sets a whole list and the query says
// one: "add one more rule to a rotator" is not `rotator set-rules`.
func replacesAll(path, query string) bool {
	last := lastPathWords(path)
	one := last[len(last)-1]
	rest := strings.ReplaceAll(plainWords(query), one+" order", "") // "rule order" is that of them all
	return last[0] == "set" && endsInPlural(strings.Fields(path)) && slices.Contains(strings.Fields(rest), one)
}

// undoesAnother reports whether the command says what it undoes and the query
// does not: "roll back a delete" is neither `conversion undo-upload` nor
// `extension rollback`.
func undoesAnother(c *commandInfo, terms map[string]bool) bool {
	path := searchTokens(c.Path)
	last := lastPathWords(c.Path)
	undone := ""
	switch {
	case last[0] == "undo" && len(last) > 1:
		undone = last[1]
	case last[0] == "rollback" && len(path) > 1:
		undone = path[len(path)-2] // `extension rollback`
	}
	if undone == "" || terms[undone] || slices.ContainsFunc(searchSynonyms[undone], func(s string) bool { return terms[s] }) {
		return false
	}
	return !slices.ContainsFunc(c.Tasks, func(task taskInfo) bool {
		return slices.ContainsFunc(task.Phrases, func(phrase string) bool {
			words := searchTokens(phrase)
			return words[0] == "undo" && terms[words[len(words)-1]]
		})
	})
}

// renamesAnother reports whether the query renames something and the command
// neither renames nor updates what the query names: "rename a key" matched
// `user update` in full.
func renamesAnother(c *commandInfo, query string, terms []string) bool {
	path := searchTokens(c.Path)
	if !slices.Contains(terms, "rename") || slices.Contains(path, "rename") {
		return false
	}
	last := len(path) - 1
	if path[last] != "update" {
		return true
	}
	thing := path[last-1]
	return !slices.Contains(terms, thing) &&
		(thing != "network" || !slices.Contains(path, "ppc") || !trafficSource.MatchString(plainWords(query)))
}

// groupsByAnother is a query for "X by Y" whose command groups rows and has Y
// only in its prose: no flag, value, page or phrase of it is a Y to group by.
func groupsByAnother(c *rankCorpus, d *rankDoc, query string) bool {
	if d.cmd == nil || !slices.ContainsFunc(d.cmd.Flags, func(f flagInfo) bool {
		return slices.Contains([]string{"breakdown", "group-by", "by"}, kebab(f.Name))
	}) {
		return false
	}
	tokens := searchTokens(query)
	for i, t := range tokens {
		if !groupingCues[t] || i+1 == len(tokens) {
			continue
		}
		prose, structural := false, false
		for f := range d.labels {
			for form := range c.forms(tokens[i+1]) {
				if l, ok := d.labels[f][form]; ok {
					prose, structural = prose || !l.structural, structural || l.structural
				}
			}
		}
		if prose && !structural {
			return true
		}
	}
	return false
}

// weakness is why the first result is not a confident answer.
func (a searchAnswer) weakness() string {
	if a.doubt != "" {
		return a.doubt
	}
	return fmt.Sprintf("the first matches %.0f%% of its words", a.Results[0].Coverage*100)
}

// leadOver is key's score in one ranking over the best other command's:
// under 1 where the ranking puts another command first.
func leadOver(ranked []rankedCommand, key string) float64 {
	own, next := 0.0, 0.0
	for _, r := range ranked {
		switch {
		case r.key == key:
			own = r.score
		case r.cmd != nil && r.score > next:
			next = r.score
		}
	}
	switch {
	case own == 0:
		return 0
	case next == 0:
		return math.Inf(1)
	}
	return own / next
}

// quietRefusal is why --quiet does not print the first result, or "": a
// wrong first result matches the words too, so good_match is not enough.
func quietRefusal(a searchAnswer) string {
	switch {
	case len(a.Results) == 0:
		return "nothing matched"
	case !a.GoodMatch:
		return a.weakness()
	case len(a.UnknownTerms) > 0:
		return "no command mentions " + strings.Join(a.UnknownTerms, ", ")
	case a.elsewhere != "":
		return "the first is no " + a.elsewhere + " command"
	case a.ungrouped:
		return "the first groups its figures, which the query does not ask for"
	case !a.named && a.lead < quietLead:
		return "the first two results are too close to call"
	}
	return ""
}

// foldTerms puts an inflected word the index does not know into the form it
// does ("imported" → import), drops a repeat that makes, and lists the words
// that still match nothing. Both corpora index the same text, so either one's
// vocabulary answers.
func foldTerms(c *rankCorpus, terms []string) (folded, unknown []string) {
	unknown = []string{}
	seen := map[string]bool{}
	for _, t := range terms {
		if !c.known(t) {
			if l := c.lemmaOf(t); l != "" {
				t = l
			} else {
				unknown = append(unknown, t)
			}
		}
		if !seen[t] {
			seen[t] = true
			folded = append(folded, t)
		}
	}
	return folded, unknown
}

// namesAGroup reports whether the query names one of d's pages or phrases in
// full.
func namesAGroup(d *rankDoc, terms map[string]bool) bool {
	if d == nil {
		return false
	}
	for _, g := range d.groups {
		if coveredBy(g.tokens, terms) {
			return true
		}
	}
	return false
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
	Short: "Find the command for a task: ranks commands, flags, flag values and UI pages by your words (offline)",
	Long: "Searches every command's name, aliases, description, examples, flags, the values\n" +
		"its flags accept, and the tasks it runs: the web UI page that does the same (\"Spy\",\n" +
		"\"Update CPC\") and the words people use for it (\"realtime traffic\"). Lists the best\n" +
		"matches (5 by default), best first, each with why it matched, the share of your\n" +
		"words it matched (coverage) and a command line to try. Plural forms, common\n" +
		"synonyms (referrer/referer, offer/campaign, dead/broken, undo/revert, link/url,\n" +
		"create/add/new/set up, delete/remove/get rid), the web UI's own names (redirector\n" +
		"for rotator), inflected forms (imported, charged) and split words (real time,\n" +
		"real-time) match. Asking for a new thing by its name (\"create a campaign for\n" +
		"push traffic\", \"I need a goal\") puts first the one command ending in create\n" +
		"that makes it; a tracker has two.\n" +
		"Misspellings are not corrected: a word no command mentions is listed above the\n" +
		"results (unknown_terms in JSON); the commands lack it or call it something else.\n" +
		"No server is contacted.\n\n" +
		"good_match says whether the first is a confident answer (it matched at least three\n" +
		"quarters of your words, removes something only when one of your words asks for\n" +
		"that and it names what goes, and renames or undoes nothing else than you said);\n" +
		"a table and the hint say why when it is not. A command's own words, and nothing\n" +
		"more, are that command in any order (\"remove a goal\" is goal delete).\n" +
		"--quiet prints that first command alone, and asks more before it does, so a\n" +
		"script never runs a guess: a confident answer, every word one a command has,\n" +
		"and a first result scoring at least 1.25 times the next command (unless your\n" +
		"words are a page's, a task's or a command's own, or ask for a new thing).\n" +
		"Otherwise it exits 1 with the candidates in its hint. Without --quiet it fails\n" +
		"(exit 1) only when nothing matches, or when the words name a web UI page no\n" +
		"command does, and then it says where that is done instead.\n" +
		"\n" +
		"Search matches words, not meaning: on 36 tasks as an agent phrased them, written\n" +
		"before this version was measured, the first result was right for 27 and the first\n" +
		"five held the right command for 34. A model reading `p202 commands --brief` chose\n" +
		"right first for 34: an agent choosing a command does better reading the catalog.",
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
		fmt.Fprintf(w, "No confident match for %q (%s); the closest:\n\n", a.Query, a.weakness())
		defer fmt.Fprintln(w, "\n"+a.Hint)
	}
	for _, r := range a.Results {
		fmt.Fprintf(w, "%s — %s\n", r.Command, r.Short)
		fmt.Fprintf(w, "    matched: %s\n", strings.Join(r.Matched, "; "))
		if r.Try != "" {
			fmt.Fprintf(w, "    try: %s\n", r.Try)
		}
	}
	return nil
}

func init() {
	searchCmd.Flags().Int("limit", defaultSearchLimit, "Most results to show")
	rootCmd.AddCommand(searchCmd)
}
