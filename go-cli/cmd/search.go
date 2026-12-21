package cmd

import (
	"fmt"
	"io"
	"math"
	"os"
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
	// "get rid of": "rid" says nothing else.
	{"delete", "remove", "rid"},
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

// searchWords preserves quantity distinctions such as company vs companies.
func searchWords(text string) []string {
	return strings.FieldsFunc(strings.ToLower(text), func(r rune) bool {
		return !unicode.IsLetter(r) && !unicode.IsDigit(r)
	})
}

// searchTokens splits text into lower-case, stemmed words, with compounds joined.
func searchTokens(text string) []string {
	fields := searchWords(text)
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
	grouping := false
	for _, t := range searchTokens(query) {
		if groupingCues[t] {
			grouping = true
		}
	}
	terms := meaningfulTokens(query)
	return terms, grouping && !containsString(terms, groupingTerm)
}

type searchResult struct {
	Command string  `json:"command"`
	Short   string  `json:"short"`
	Score   float64 `json:"score"`
	// Coverage is the share of the query's words the command matched.
	Coverage float64  `json:"coverage"`
	Matched  []string `json:"matched"`
	Try      string   `json:"try,omitempty"`
	// Effect is what running it does: read, write or destructive
	// (command_effects.go). WritesWith are the flags that make a read write.
	Effect     commandEffect `json:"effect"`
	WritesWith []string      `json:"writes_with,omitempty"`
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
	Hint string `json:"hint,omitempty"`
	// Intent is what the request asks for, read or change, by its verb;
	// "unstated" when it has none (search_effect.go).
	Intent  searchIntent   `json:"intent"`
	Results []searchResult `json:"results"`
	// Steps are a request of several tasks, part by part.
	Steps []searchStep `json:"steps,omitempty"`

	// notInCLI is the UI page (or task) no command does, when the query
	// names it.
	notInCLI *taskInfo
	// lead is the first result's score over the next command's in the ranker
	// that separates them most; named, that the query is its page or phrase.
	lead  float64
	named bool
}

// commandLine is what a result offers to run: its try line, or the command.
func (r searchResult) commandLine() string {
	if r.Try != "" {
		return r.Try
	}
	return r.Command
}

func runSearch(tree commandTree, words []string, limit int) searchAnswer {
	return searchCorpora(buildSummedCorpus(tree), buildBM25FCorpus(tree), strings.Join(words, " "), limit)
}

// searchCorpora answers a request, and each of its parts when it has several.
func searchCorpora(summed, bm25f *rankCorpus, query string, limit int) searchAnswer {
	answer := searchRequest(summed, bm25f, query, limit, askOf(query, intentUnstated))
	if answer.notInCLI == nil && len(answer.Results) > 0 {
		addSearchSteps(summed, bm25f, &answer, limit)
	}
	return answer
}

// searchRequest ranks the commands for one request, or one part of one.
func searchRequest(summed, bm25f *rankCorpus, query string, limit int, ask searchAsk) searchAnswer {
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
	terms, grouping := parseSearchQuery(words)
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
	if len(terms) == 0 || (invalidRecordSelection(query) && len(requestParts(query)) <= 1) {
		return answer
	}
	// Resolve an explicit record ID just as we would in a sequence.
	// Ranking on its own may prefer a related command, e.g. preferences.
	if ask.single {
		if _, identified := lookupWords(query); identified {
			if explicitGet(query) {
				ask.intent, ask.verb = intentRead, "get"
				answer.Intent = intentRead
			}
			if ask.intent == intentRead {
				if target, scoped := scopedFollowUp("", query, ask); scoped && target != "" {
					exact := directStep(bm25f, target, terms)
					if exact.GoodMatch {
						answer.Results, answer.GoodMatch = exact.Results, true
						return answer
					}
				}
			}
		}
	}
	if ask.intent == intentRead && ask.requestsCheck {
		if path := urlCheckTarget(query); path != "" {
			exact := directStep(bm25f, path, terms)
			if exact.GoodMatch {
				answer.Results = exact.Results
				answer.GoodMatch = path != "p202 conversion postback-url"
				if !answer.GoodMatch {
					answer.Hint = "This shows the postback URL. It does not test delivery."
				}
				return answer
			}
		}
	}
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
	fused = orderByEffect(fused, bySummed, byBM25F, terms, ask)
	for _, f := range fused {
		// Removing an alias requires an alias ID. A customer reference
		// alone never asks for this secondary record.
		if f.key == "p202 ltv customer alias remove" && !ask.words[stemWord("alias")] && !ask.words[stemWord("aliases")] {
			continue
		}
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

			Effect:     effectOfLine(f.key, f.try),
			WritesWith: commandWritesWith[f.key],
		})
		if len(answer.Results) == limit {
			break
		}
	}
	if path := collectionPath(nouns); path != "" && (len(answer.Results) == 0 || answer.Results[0].Command != path) {
		if exact := directStep(bm25f, path, terms); exact.GoodMatch {
			answer.Results = exact.Results
		}
	}
	// Resolve a literal target before returning alternatives. Still use
	// the rankers' real scores and unknown words for the quiet-output gate.
	staged := ask.words["change"] && (ask.verb == "discard" || ask.verb == "apply" || (ask.deletion() && ask.words["staged"]))
	if (ask.recordAction() || staged) && (ask.single || len(requestParts(query)) == 1) {
		if path, known := namedRecordAction(bm25f, query, ask, true); known || staged {
			if len(answer.Results) > 0 && answer.Results[0].Command == path {
				answer.Results = answer.Results[:1]
			} else {
				answer.Results = directStep(bm25f, path, terms).Results
			}
		}
	}
	answer.GoodMatch = len(answer.Results) > 0 && answer.Results[0].Coverage >= confidentCoverage
	if !answer.GoodMatch {
		answer.Hint = weakMatchHint
	}
	readFirst(&answer, ask, fused, terms)
	if len(answer.Results) > 0 {
		first := answer.Results[0].Command
		answer.lead = math.Max(leadOver(bySummed, first), leadOver(byBM25F, first))
		answer.named = namesAGroupExactly(docs[first], termSetOf(terms))
	}
	return answer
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
		return fmt.Sprintf("the first result matches %.0f%% of its words", a.Results[0].Coverage*100)
	case len(a.UnknownTerms) > 0:
		return "no command mentions " + strings.Join(a.UnknownTerms, ", ")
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
		"create/add/new/set up), inflected forms (imported, charged) and split words (real\n" +
		"time, real-time) match.\n" +
		"Misspellings are not corrected: a word no command mentions is listed above the\n" +
		"results (unknown_terms in JSON); the commands lack it or call it something else.\n" +
		"No server is contacted.\n\n" +
		"good_match says whether the first is a confident answer (it matched at least three\n" +
		"quarters of your words); a table says so above the list when it is not. --quiet\n" +
		"prints that first command alone, and asks more before it does, so a script never\n" +
		"runs a guess: a confident answer, every word one a command has, and a first\n" +
		"result scoring at least 1.25 times the next command (unless your words are a\n" +
		"page's or a task's own name). Otherwise it exits 1 with the candidates in its\n" +
		"hint. Without --quiet it fails (exit 1) only when nothing matches, or when the\n" +
		"words name a web UI page no command does, and then it says where that is done\n" +
		"instead.\n\n" +
		"Each result says its effect: read, write or destructive (deletes, merges, rotates\n" +
		"or applies a staged change). A request that asks to read (show, list, which, is\n" +
		"...) gets the commands that only read first, as a ranking of their own; a\n" +
		"destructive command comes last unless the request names its act (delete, merge)\n" +
		"or is its task's phrase word for word. intent in JSON says how the request was\n" +
		"read. A request of several tasks (\"list the staged changes, then apply the\n" +
		"first one\") is also answered part by part, under steps.\n\n" +
		"Search matches words, not meaning: on 36 tasks as an agent phrased them, written\n" +
		"before this version was measured, the first result was right for 27 and the first\n" +
		"five held the right command for 34. A model reading `p202 commands --brief` chose\n" +
		"right first for 34: an agent choosing a command does better reading the catalog.",
	Example: "  p202 search breakdown by browser\n  p202 search realtime traffic\n  p202 search dead links --json\n  p202 search undo url change\n" +
		"  p202 search \"list the staged changes, show the first one, then apply it\" --json",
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
		fmt.Fprintf(w, "No confident match for %q (the first matches %.0f%% of its words); the closest:\n\n", a.Query, a.Results[0].Coverage*100)
		defer fmt.Fprintln(w, "\n"+a.Hint)
	}
	writeSearchResults(w, a.Results, "")
	for _, step := range a.Steps {
		fmt.Fprintf(w, "\n%q:\n", step.Part)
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
		fmt.Fprintf(w, "%s    matched: %s\n", indent, strings.Join(r.Matched, "; "))
		if r.Try != "" {
			fmt.Fprintf(w, "%s    try: %s\n", indent, r.Try)
		}
	}
}

func init() {
	searchCmd.Flags().Int("limit", defaultSearchLimit, "Most results to show")
	rootCmd.AddCommand(searchCmd)
}
