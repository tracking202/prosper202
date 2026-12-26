package cmd

import (
	"fmt"
	"sort"
	"strconv"
	"strings"
	"time"
)

// A reporting request ("profit by country this month", "clicks per day in
// october", "which landing page converts best") has a structure the word
// rankers cannot read: "profit" and "country" are words of many commands,
// and the request is for the one that groups rows by country. reportIntent
// reads that structure: a grouping named after a cue ("by X", "per X",
// "for each X", "which X ... best", "top X") or a time bucket ("per day",
// "daily"), and around it only words of a report: a measure, a window,
// words asking to see numbers. Every grouping, bucket, window and measure is
// read from the commands' own flags and the values they accept. When any
// word is left over the request is not read as a report, and search answers
// as it did without this step.

// Flags read by what their names say. A grouping flag says it groups rows;
// a report command has a reporting window and a grouping or bucket flag.
var (
	reportGroupingFlags = map[string]bool{"breakdown": true, "group-by": true, "by": true}
	reportMeasureFlags  = map[string]bool{"metric": true, "sort": true}
)

// The words below are English, not anything a flag spells: words that rank
// rows, words asking to see numbers rather than change anything, and the
// time words around a window.
var (
	reportSuperlatives = stemmedSet("most", "best", "worst", "top", "highest", "lowest", "least", "fewest", "biggest", "largest", "smallest", "bottom")
	// reportLowWords ask for the bottom of a ranking.
	reportLowWords = stemmedSet("lowest", "least", "fewest", "smallest", "bottom")
	// reportGoodWords rank by what is good, which the measure decides: the
	// best profit is the highest and the best CPA the lowest.
	reportGoodWords = map[string]string{stemWord("best"): rankBest, stemWord("worst"): rankWorst}
	// reportMeasureLessIsBetter says of each measure a sort flag takes
	// whether less of it is better.
	reportMeasureLessIsBetter = map[string]bool{
		"total_cost": true, "cpa": true, "avg_cpc": true,
		"total_clicks": false, "total_click_throughs": false, "total_leads": false, "total_income": false, "total_net": false,
		"epc": false, "conv_rate": false, "roi": false,
		"clicks_per_day": false, "conversions_per_day": false, "revenue_per_day": false,
	}
	reportCueWords = stemmedSet("show", "see", "view", "get", "list", "give", "display", "report", "stats", "statistics",
		"performance", "perform", "performing", "breakdown", "numbers", "metrics", "results", "total", "totals", "data",
		"compare", "much", "many", "rank", "sort", "count")
	// reportGroupCues introduce a grouping; "grouped" and "broken down"
	// stand before "by".
	reportGroupCues  = stemmedSet("by", "per", "each", "every")
	reportByWords    = stemmedSet("grouped", "broken", "down")
	reportWhichWords = stemmedSet("which", "what")
	// reportLastWords mean "the one before now" in a window.
	reportLastWords = stemmedSet("last", "past", "previous")
	reportThisWords = stemmedSet("this", "current")
	reportTimeUnits = stemmedSet("hour", "day", "week", "month", "quarter", "year")
	// A boundary or exclusion does not ask for the whole named period.
	reportWindowModifiers = stemmedSet("since", "until", "through", "before", "after", "not", "except", "excluding")
	reportWindowCounts    = map[string]string{
		"one": "1", "two": "2", "three": "3", "four": "4", "five": "5", "six": "6", "seven": "7", "eight": "8", "nine": "9",
		"ten": "10", "eleven": "11", "twelve": "12", "thirteen": "13", "fourteen": "14", "fifteen": "15", "sixteen": "16",
		"seventeen": "17", "eighteen": "18", "nineteen": "19", "twenty": "20", "thirty": "30", "forty": "40", "fifty": "50",
		"sixty": "60", "seventy": "70", "eighty": "80", "ninety": "90",
	}
	reportMonthPrep = stemmedSet("in", "during", "for", "of")
	reportMonths    = map[string]time.Month{
		"january": 1, "jan": 1, "february": 2, "feb": 2, "march": 3, "mar": 3, "april": 4, "apr": 4, "may": 5,
		"june": 6, "jun": 6, "july": 7, "jul": 7, "august": 8, "aug": 8, "september": 9, "sep": 9, "sept": 9,
		"october": 10, "oct": 10, "november": 11, "nov": 11, "december": 12, "dec": 12,
	}
	// reportMeasureWords are measures the flags spell another way: a sale
	// is a conversion, and to convert best is the highest conversion rate.
	reportMeasureWords = map[string]string{"conversion rate": "conv rate", "convert": "conv rate", "converting": "conv rate", "sale": "conversion",
		// "how much money did I make", "which campaign earned the most"
		"money": "profit", "make": "profit", "made": "profit", "earn": "profit", "earned": "profit"}
	// reportGroupingWords are groupings people name in other words than the
	// flags' values.
	reportGroupingWords = map[string]string{"operating system": "platform", "os": "platform", "lander": "landing page",
		"state": "region", "carrier": "isp", "search term": "keyword", "ad": "text ad", "creative": "text ad"}
	// reportEarnWords are a measure only beside an amount or a ranking:
	// "how much did I make", never "make a report by country".
	reportEarnWords = stemmedSet("make", "made", "earn", "earned")
	// reportAmountWords ask for a total ("how much did I spend today").
	reportAmountWords = stemmedSet("much", "many", "total", "totals")
)

// The ways a request ranks rows. rankTop is "top", which any other word
// overrides ("top 5 campaigns with the lowest cpa").
const (
	rankTop   = "top"
	rankHigh  = "high"
	rankLow   = "low"
	rankBest  = "best"
	rankWorst = "worst"
)

func stemmedSet(words ...string) map[string]bool {
	out := map[string]bool{}
	for _, w := range words {
		out[stemWord(w)] = true
	}
	return out
}

func tokenJoin(s string) string { return strings.Join(searchTokens(s), " ") }

// reportCommand is a report command as the intent step reads it.
type reportCommand struct {
	info      *commandInfo
	groupings []*flagInfo
	interval  *flagInfo
	flags     map[string]*flagInfo
	naming    [][]string
	leafJoin  string
	bigrams   map[[2]string]bool
	// groupTasks counts its tasks that set a grouping or bucket flag: the
	// command whose own pages group rows (Analyze › Countries is report
	// breakdown --breakdown country). pageTasks counts its UI pages.
	groupTasks, pageTasks int
}

func reportCommandsOf(tree commandTree) []*reportCommand {
	var out []*reportCommand
	for i := range tree.Commands {
		c := &tree.Commands[i]
		if !searchable(c) {
			continue
		}
		rc := &reportCommand{info: c, flags: map[string]*flagInfo{}}
		for j := range c.Flags {
			f := &c.Flags[j]
			rc.flags[f.Name] = f
			switch {
			case len(f.AllowedValues) == 0:
			case reportGroupingFlags[f.Name]:
				rc.groupings = append(rc.groupings, f)
			case f.Name == "interval":
				rc.interval = f
			}
		}
		if p := rc.flags["period"]; p == nil || len(p.AllowedValues) == 0 || (len(rc.groupings) == 0 && rc.interval == nil) {
			continue
		}
		words := strings.Fields(c.Path)[1:]
		leaf := words[len(words)-1]
		rc.naming = append(rc.naming, searchTokens(leaf))
		for _, a := range c.Aliases {
			rc.naming = append(rc.naming, searchTokens(a))
		}
		for _, w := range words[:len(words)-1] {
			rc.naming = append(rc.naming, searchTokens(w))
		}
		rc.leafJoin = stemWord(strings.ReplaceAll(leaf, "-", ""))
		text := []string{c.Short, c.Long}
		for _, f := range c.Flags {
			text = append(text, f.Usage)
		}
		rc.bigrams = map[[2]string]bool{}
		for _, s := range text {
			toks := searchTokens(s)
			for k := 0; k+1 < len(toks); k++ {
				rc.bigrams[[2]string{toks[k], toks[k+1]}] = true
			}
		}
		for _, t := range c.Tasks {
			if len(t.UIPages) > 0 {
				rc.pageTasks++
			}
			for f := range taskFlags(t.Run) {
				if rc.isGroupingFlag(f) {
					rc.groupTasks++
					break
				}
			}
		}
		out = append(out, rc)
	}
	return out
}

func (rc *reportCommand) isGroupingFlag(name string) bool {
	if rc.interval != nil && rc.interval.Name == name {
		return true
	}
	for _, g := range rc.groupings {
		if g.Name == name {
			return true
		}
	}
	return false
}

// flagValueFor is what f takes for words: a value, or an alias as the
// query spelled it ("--breakdown referrer"); "" when f takes neither.
func flagValueFor(f *flagInfo, words string) string {
	if f == nil {
		return ""
	}
	for _, v := range f.AllowedValues {
		if tokenJoin(v) == words {
			return v
		}
	}
	for _, a := range sortedKeys(f.ValueAliases) {
		if tokenJoin(a) == words {
			return a
		}
	}
	return ""
}

// measureValueFor is the value f takes for a measure: one of its forms as a
// value or alias, or as a value less its "total"/"avg" qualifier.
func measureValueFor(f *flagInfo, forms []string) string {
	if f == nil {
		return ""
	}
	for _, form := range forms {
		if v := flagValueFor(f, form); v != "" {
			return v
		}
	}
	for _, v := range f.AllowedValues {
		if bare := measureBare(v); bare != "" && containsString(forms, bare) {
			return v
		}
	}
	return ""
}

func measureBare(v string) string {
	toks := searchTokens(v)
	if len(toks) > 1 && (toks[0] == "total" || toks[0] == "avg") {
		return strings.Join(toks[1:], " ")
	}
	return ""
}

// reportVocab is what the flags of the whole tree say: the groupings, the
// buckets, the windows and the measures.
type reportVocab struct {
	dims      [][]string // longest first
	intervals map[string]bool
	periods   []periodForm // longest first
	measures  map[string][]string
	measureBy [][]string // measure phrases, longest first
	// bigrams are word pairs the report commands' text has, for a word
	// standing with a grouping ("traffic source").
	bigrams map[[2]string]bool
}

type periodForm struct {
	value string
	words []string
}

func buildReportVocab(tree commandTree, rcs []*reportCommand, known func(string) bool) reportVocab {
	v := reportVocab{intervals: map[string]bool{}, measures: map[string][]string{}, bigrams: map[[2]string]bool{}}
	seenDim, seenPeriod := map[string]bool{}, map[string]bool{}
	for _, rc := range rcs {
		for b := range rc.bigrams {
			v.bigrams[b] = true
		}
		for _, g := range rc.groupings {
			for _, s := range append(append([]string{}, g.AllowedValues...), sortedKeys(g.ValueAliases)...) {
				if w := tokenJoin(s); w != "" && !seenDim[w] {
					seenDim[w] = true
					v.dims = append(v.dims, strings.Fields(w))
				}
			}
		}
		if rc.interval != nil {
			for _, s := range rc.interval.AllowedValues {
				v.intervals[tokenJoin(s)] = true
			}
		}
		for _, p := range rc.flags["period"].AllowedValues {
			if seenPeriod[p] {
				continue
			}
			seenPeriod[p] = true
			v.periods = append(v.periods, periodForm{p, searchTokens(p)})
			if split := splitPeriod(p, known); len(split) > 1 {
				v.periods = append(v.periods, periodForm{p, split})
			}
		}
	}
	addMeasure := func(phrase string, forms ...string) {
		if phrase == "" {
			return
		}
		for _, f := range forms {
			if !containsString(v.measures[phrase], f) {
				v.measures[phrase] = append(v.measures[phrase], f)
			}
		}
	}
	for _, c := range tree.Commands {
		for _, f := range c.Flags {
			if !reportMeasureFlags[f.Name] || len(f.AllowedValues) == 0 {
				continue
			}
			if f.Name == "metric" {
				for _, val := range f.AllowedValues {
					w := tokenJoin(val)
					addMeasure(w, w)
					if bare := measureBare(val); bare != "" {
						addMeasure(bare, bare)
					}
				}
			}
			// A sort flag's values include row keys (name, hour_of_day);
			// its aliases are measures only.
			for _, a := range sortedKeys(f.ValueAliases) {
				w := tokenJoin(a)
				addMeasure(w, w)
			}
		}
	}
	for _, w := range sortedKeys(reportGroupingWords) {
		if k := tokenJoin(w); !seenDim[k] {
			seenDim[k] = true
			v.dims = append(v.dims, strings.Fields(k))
		}
	}
	phrases := make([]string, 0, len(v.measures))
	for phrase := range v.measures {
		phrases = append(phrases, phrase)
	}
	sort.Strings(phrases)
	for _, phrase := range phrases {
		if !strings.Contains(phrase, " ") {
			for _, s := range searchSynonyms[phrase] {
				addMeasure(s, phrase)
			}
		}
	}
	for word, to := range reportMeasureWords {
		if forms, ok := v.measures[to]; ok {
			addMeasure(tokenJoin(word), forms...)
		}
	}
	for phrase := range v.measures {
		v.measureBy = append(v.measureBy, strings.Fields(phrase))
	}
	longestFirst := func(list [][]string) {
		sort.Slice(list, func(i, j int) bool {
			if len(list[i]) != len(list[j]) {
				return len(list[i]) > len(list[j])
			}
			return strings.Join(list[i], " ") < strings.Join(list[j], " ")
		})
	}
	// A time bucket is read as a bucket, never as a grouping ("by day" is
	// report timeseries --interval day, not a dimension named day).
	dims := v.dims[:0]
	for _, d := range v.dims {
		if len(d) != 1 || !v.intervals[d[0]] {
			dims = append(dims, d)
		}
	}
	v.dims = dims
	longestFirst(v.dims)
	longestFirst(v.measureBy)
	sort.SliceStable(v.periods, func(i, j int) bool { return len(v.periods[i].words) > len(v.periods[j].words) })
	return v
}

// splitPeriod spells a window value as words: last7 is "last 7", thismonth
// "this month" (a run of letters splits where both halves are words the
// index or the stopwords know).
func splitPeriod(p string, known func(string) bool) []string {
	var out []string
	runs := []string{}
	cur := ""
	for i, r := range p {
		if i > 0 && (r >= '0' && r <= '9') != (p[i-1] >= '0' && p[i-1] <= '9') {
			runs = append(runs, cur)
			cur = ""
		}
		cur += string(r)
	}
	runs = append(runs, cur)
	for _, run := range runs {
		split := false
		for k := 2; k+2 <= len(run) && run[0] > '9'; k++ {
			a, b := stemWord(run[:k]), stemWord(run[k:])
			if known(a) && known(b) {
				out = append(out, a, b)
				split = true
				break
			}
		}
		if !split {
			out = append(out, stemWord(run))
		}
	}
	return out
}

// dimRef is a grouping as the query wrote it, and each way to read it: a
// value's words, maybe with a word before or after them that the command's
// own text must have beside them ("traffic source" is a value of one
// command and "source" said of traffic in another's).
type dimRef struct {
	readings []dimReading
	text     string
}

type dimReading struct{ words, before, after string }

type reportParse struct {
	reportPath string // a named report with no grouping or bucket
	tokens     []string
	used       []bool
	dims       []dimRef
	interval   string
	measure    []string
	// The query's own words for the bucket, measure and window, for
	// "matched".
	intervalText, measureText string
	period                    string
	from, to                  string
	timeText                  string
	// ranks are the ways its superlatives order rows, rankText those words.
	ranks    []string
	rankText []string
	top      int
	cue      bool
}

func isReportStop(t string) bool {
	return searchStopwordSet[t] || (len(t) < 2 && !isDigits(t))
}

func isDigits(s string) bool {
	if s == "" {
		return false
	}
	for _, r := range s {
		if r < '0' || r > '9' {
			return false
		}
	}
	return true
}

const reportTotalsCommand = "p202 report summary"

// namedWindowReport recognizes a dashboard or summary requested for the
// parsed period. Qualifiers such as "campaign" or "delete" leave the
// request to the ranker.
func (p *reportParse) namedWindowReport() string {
	if p.period == "" {
		return ""
	}
	var name []string
	for i, word := range p.tokens {
		if p.used[i] {
			continue
		}
		switch word {
		case "show", "display", "get", "give", "me", "my", "our", "a", "an", "the", "for", "over", "please":
			continue
		}
		name = append(name, word)
	}
	switch strings.Join(name, " ") {
	case "dashboard", "overview", "dashboard overview":
		return "p202 dashboard"
	case "summary", "report summary", "summary report":
		return reportTotalsCommand
	}
	return ""
}

// parseReport reads the query's report structure, or nil when it has none.
func parseReport(query string, v reportVocab, now time.Time, total bool) *reportParse {
	toks, written := searchTokensAsWritten(query)
	periods := map[string]bool{}
	for _, pf := range v.periods {
		periods[pf.value] = true
	}
	p := &reportParse{tokens: toks, used: make([]bool, len(toks))}
	for _, w := range timeWindowsOf(toks, written, periods) {
		if w.period == "" || (p.period != "" && p.period != w.period) {
			return nil // no line can carry the window (runSearch says so)
		}
		p.period, p.timeText = w.period, w.text
		for i := w.at; i < w.end; i++ {
			p.used[i] = true
		}
	}
	if len(bucketsOf(toks, written, v.intervals)) > 1 {
		return nil // no line takes two buckets
	}
	n := len(toks)
	asWritten := func(i, j int) string { return strings.Join(written[i:j], " ") }
	norm := func(i int) string {
		if reportLastWords[toks[i]] {
			return "last"
		}
		return toks[i]
	}
	matchAt := func(i int, phrase []string) bool {
		if i < 0 || i+len(phrase) > n {
			return false
		}
		for k, w := range phrase {
			if p.used[i+k] || (k == 0 && norm(i) != w) || (k > 0 && toks[i+k] != w) {
				return false
			}
		}
		return true
	}
	mark := func(i, k int) {
		for j := i; j < i+k; j++ {
			p.used[j] = true
		}
	}

	// The window: a period value, a month, or other time words.
	for i := 0; i < n; i++ {
		for _, pf := range v.periods {
			if !matchAt(i, pf.words) {
				continue
			}
			if p.period != "" && p.period != pf.value {
				return nil // two windows: a comparison, not one report
			}
			k := len(pf.words)
			if isDigits(pf.words[k-1]) && i+k < n && reportTimeUnits[toks[i+k]] {
				k++
			}
			p.period, p.timeText = pf.value, asWritten(i, i+k)
			mark(i, k)
			break
		}
	}
	for i := 0; i < n; i++ {
		if p.used[i] {
			continue
		}
		afterPrep := i > 0 && reportMonthPrep[toks[i-1]]
		hasYear := i+1 < n && len(toks[i+1]) == 4 && isDigits(toks[i+1])
		if m, ok := reportMonths[toks[i]]; ok && (afterPrep || hasYear) {
			if p.from != "" || p.period != "" {
				return nil
			}
			year := now.Year()
			if m > now.Month() {
				year--
			}
			k := 1
			if hasYear {
				year, _ = strconv.Atoi(toks[i+1])
				k = 2
			}
			first := time.Date(year, m, 1, 0, 0, 0, 0, time.UTC)
			p.from, p.to = first.Format("2006-01-02"), first.AddDate(0, 1, -1).Format("2006-01-02")
			p.timeText = asWritten(i, i+k)
			mark(i, k)
			if afterPrep {
				p.used[i-1] = true
			}
			continue
		}
		if reportLastWords[toks[i]] || reportThisWords[toks[i]] {
			j := i + 1
			if j < n && isDigits(toks[j]) {
				j++
			}
			if j < n && reportTimeUnits[toks[j]] {
				return nil // a window the period values did not read
			}
		}
	}

	if total {
		// Only the window remains after accountTotal. A recognized part of
		// a range cannot stand for the whole of it ("since yesterday").
		for i, word := range toks {
			if p.used[i] {
				continue
			}
			switch word {
			case "the", "for", "in", "on", "over", "during", "within":
				continue
			}
			return nil
		}
		p.reportPath = reportTotalsCommand
		return p
	}
	if path := p.namedWindowReport(); path != "" {
		p.reportPath = path
		return p
	}

	// dimAt matches a grouping's words at i, with a word before or after
	// them only where a report command's text has the two together.
	dimAt := func(i int) (dimRef, int) {
		best, end := dimRef{}, -1
		for _, lead := range []int{0, 1} {
			at := i + lead
			if lead == 1 && (i >= n || p.used[i] || isReportStop(toks[i])) {
				continue
			}
			for _, d := range v.dims {
				if !matchAt(at, d) || (lead == 1 && !v.bigrams[[2]string{toks[i], d[0]}]) {
					continue
				}
				r := dimReading{words: strings.Join(d, " ")}
				if lead == 1 {
					r.before = toks[i]
				}
				e := at + len(d)
				if e < n && !p.used[e] && !isReportStop(toks[e]) && v.bigrams[[2]string{d[len(d)-1], toks[e]}] {
					r.after = toks[e]
					e++
				}
				switch {
				case e > end:
					best, end = dimRef{readings: []dimReading{r}}, e
				case e == end:
					best.readings = append(best.readings, r)
				}
			}
		}
		if end > 0 {
			best.text = asWritten(i, end)
		}
		return best, end
	}
	addDim := func(ref dimRef, start, end int) {
		mark(start, end-start)
		p.dims = append(p.dims, ref)
	}
	nextWord := func(i int) int {
		for i < n && !p.used[i] && isReportStop(toks[i]) {
			i++
		}
		return i
	}

	// "by X", "per X", "for each X", "grouped by X", "by X and Y"; "per
	// day", "by week" (a bucket, unless it is "day of the week").
	for i := 0; i < n; i++ {
		if p.used[i] || !reportGroupCues[toks[i]] {
			continue
		}
		j := nextWord(i + 1)
		if j >= n {
			continue
		}
		if v.intervals[toks[j]] && !p.used[j] && (j+1 >= n || toks[j+1] != "of") {
			p.interval, p.intervalText = toks[j], written[j]
			mark(i, 1)
			mark(j, 1)
			continue
		}
		ref, end := dimAt(j)
		if end < 0 {
			continue
		}
		mark(i, 1)
		for k := i - 1; k >= 0 && reportByWords[toks[k]]; k-- {
			p.used[k] = true
		}
		addDim(ref, j, end)
		for end+1 < n && toks[end] == "and" {
			ref2, end2 := dimAt(end + 1)
			if end2 < 0 {
				break
			}
			mark(end, 1)
			addDim(ref2, end+1, end2)
			end = end2
		}
	}

	// A grouping right after a superlative or "which" keeps its words from
	// the measures: "top 5 traffic sources" does not measure traffic.
	grouping := make([]bool, n)
	ranked := false
	for i := n - 1; i >= 0; i-- {
		sup := reportSuperlatives[toks[i]]
		ranked = ranked || sup
		if !ranked || (!sup && !reportWhichWords[toks[i]]) {
			continue
		}
		j := i + 1
		for j < n && !p.used[j] && (isReportStop(toks[j]) || isDigits(toks[j]) || reportCueWords[toks[j]]) {
			j++
		}
		if _, end := dimAt(j); end > 0 {
			for ; j < end; j++ {
				grouping[j] = true
			}
		}
	}

	// Measures, longest phrase first.
	ranks := p.asksAmount()
	for _, t := range toks {
		ranks = ranks || reportSuperlatives[t]
	}
	// "Made the most sales" is measured in sales: an earning word is the
	// measure only when no other is named.
	measured := false
	for i := range toks {
		for _, m := range v.measureBy {
			measured = measured || !grouping[i] && !reportEarnWords[m[0]] && matchAt(i, m)
		}
	}
	measureAt := make([]bool, n)
	for i := 0; i < n; i++ {
		if ranks && measured && reportEarnWords[toks[i]] {
			p.used[i] = true
			continue
		}
		for _, m := range v.measureBy {
			if grouping[i] || !matchAt(i, m) || (reportEarnWords[m[0]] && !ranks) {
				continue
			}
			measureAt[i] = true
			forms := v.measures[strings.Join(m, " ")]
			switch {
			case p.measureText == "":
				p.measure, p.measureText = forms, asWritten(i, i+len(m))
			case !containsString(p.measure, forms[0]):
				p.measure = nil // two measures ("cost per conversion"): no one to sort by
			}
			mark(i, len(m))
			p.cue = true
			break
		}
	}

	// Words that rank rows or ask to see numbers.
	var sups []int
	for i := 0; i < n; i++ {
		switch {
		case p.used[i]:
		case reportSuperlatives[toks[i]]:
			if i > 0 && toks[i-1] == "at" {
				return nil // "at least 10 clicks" is a filter
			}
			sups = append(sups, i)
			p.used[i] = true
			p.ranks = append(p.ranks, rankKind(toks[i]))
			p.rankText = append(p.rankText, written[i])
			if i+1 < n && isDigits(toks[i+1]) && p.top == 0 {
				if count, err := strconv.Atoi(toks[i+1]); err == nil && count > 0 {
					p.top = count
					p.used[i+1] = true
				}
			}
		case reportCueWords[toks[i]]:
			p.used[i] = true
			p.cue = true
		}
	}

	// "campaigns by profit": the grouping stands before "by" and a measure.
	for i := 0; i < n; i++ {
		if p.used[i] || toks[i] != "by" {
			continue
		}
		if j := nextWord(i + 1); j >= n || !measureAt[j] {
			continue
		}
		k := i - 1
		for k >= 0 && !p.used[k] && isReportStop(toks[k]) {
			k--
		}
		if k >= 0 && grouping[k] {
			mark(i, 1)
			continue // read whole with its superlative below
		}
		for _, d := range v.dims {
			if start := k - len(d) + 1; matchAt(start, d) {
				mark(i, 1)
				addDim(dimRef{readings: []dimReading{{words: strings.Join(d, " ")}}, text: asWritten(start, k+1)}, start, k+1)
				break
			}
		}
	}

	// "which X ... best" and "top 10 X", "best performing X".
	shape := false
	for i := 0; i < n; i++ {
		if p.used[i] || !reportWhichWords[toks[i]] {
			continue
		}
		j := nextWord(i + 1)
		later := false
		for _, s := range sups {
			later = later || s > j
		}
		if !later {
			continue
		}
		if ref, end := dimAt(j); end > 0 {
			p.used[i] = true
			addDim(ref, j, end)
			shape = true
		}
	}
	// "Which country had the most ad clicks" is one grouping, not two.
	for i := 0; i+1 < n; i++ {
		if toks[i] == "ad" && !p.used[i] && measureAt[i+1] && (len(p.dims) > 0 || p.asksAmount()) {
			p.used[i] = true
		}
	}
	for _, s := range sups {
		j := s + 1
		for j < n && ((!p.used[j] && isReportStop(toks[j])) || (j == s+1 && p.used[j] && isDigits(toks[j])) || reportCueWords[toks[j]]) {
			j++
		}
		if ref, end := dimAt(j); end > 0 {
			addDim(ref, j, end)
			shape = true
		}
	}

	// Bucket adverbs: hourly, daily, weekly, monthly.
	for i := 0; i < n; i++ {
		if p.used[i] {
			continue
		}
		for iv := range v.intervals {
			if isBucketAdverb(toks[i], iv) {
				p.interval, p.intervalText = iv, written[i]
				p.used[i] = true
			}
		}
	}
	if len(p.dims) == 0 && p.interval == "" {
		return nil
	}
	p.cue = p.cue || shape || p.period != "" || p.from != ""
	return p
}

func (p *reportParse) asksAmount() bool {
	for _, t := range p.tokens {
		if reportAmountWords[t] {
			return true
		}
	}
	return false
}

func rankKind(word string) string {
	switch {
	case reportGoodWords[word] != "":
		return reportGoodWords[word]
	case reportLowWords[word]:
		return rankLow
	case word == stemWord("top"):
		return rankTop
	}
	return rankHigh
}

// residual are the query's words the parse did not account for.
func (p *reportParse) residual() []int {
	var out []int
	for i, t := range p.tokens {
		if !p.used[i] && !isReportStop(t) {
			out = append(out, i)
		}
	}
	return out
}

// reportChoice is the command a recognised report request goes to.
type reportChoice struct {
	unreadWindow string
	rc           *reportCommand
	try          string
	reasons      []string
}

// accepts reports whether rc answers p: its flags take all p asks for
// (grouping, bucket, order, row count, window), and every word the parse
// left over names rc. named are the query's words
// that name it.
func (rc *reportCommand) accepts(p *reportParse) (named map[int]bool, ok bool) {
	if p.interval != "" && flagValueFor(rc.interval, p.interval) == "" {
		return nil, false
	}
	if len(p.dims) > 0 && len(rc.groupingFor(p)) == 0 {
		return nil, false
	}
	if len(p.ranks) > 0 {
		if _, _, ok := rc.orderFor(p); !ok && !rc.topByDefault(p) {
			return nil, false
		}
	}
	if p.top > 0 && rc.flags["limit"] == nil {
		return nil, false
	}
	if p.period != "" && flagValueFor(rc.flags["period"], p.period) == "" {
		return nil, false
	}
	if p.from != "" && (rc.flags["time-from"] == nil || rc.flags["time-to"] == nil) {
		return nil, false
	}
	named = map[int]bool{}
	for _, seq := range rc.naming {
		for i := 0; i+len(seq) <= len(p.tokens); i++ {
			if strings.Join(p.tokens[i:i+len(seq)], " ") == strings.Join(seq, " ") {
				for k := i; k < i+len(seq); k++ {
					named[k] = true
				}
			}
		}
	}
	for i := 0; i+1 < len(p.tokens); i++ {
		if p.tokens[i]+p.tokens[i+1] == rc.leafJoin {
			named[i], named[i+1] = true, true
		}
	}
	for _, i := range p.residual() {
		if !named[i] {
			return nil, false
		}
	}
	return named, true
}

// orderFor is the --sort and --sort-dir values that rank rc's rows as p
// asks. It is not ok when rc cannot sort by the measure, or the words name
// no measure or disagree on the direction.
func (rc *reportCommand) orderFor(p *reportParse) (measure, dir string, ok bool) {
	measure = measureValueFor(rc.flags["sort"], p.measure)
	if measure == "" {
		return "", "", false
	}
	column := measure
	if v, aliased := rc.flags["sort"].ValueAliases[measure]; aliased {
		column = v
	}
	for _, rank := range p.ranks {
		want := "desc"
		switch rank {
		case rankTop:
			continue
		case rankLow:
			want = "asc"
		case rankBest, rankWorst:
			less, known := reportMeasureLessIsBetter[column]
			if !known {
				return "", "", false
			}
			if less == (rank == rankBest) {
				want = "asc"
			}
		}
		if dir != "" && dir != want {
			return "", "", false
		}
		dir = want
	}
	if dir == "" {
		dir = "desc"
	}
	dir = flagValueFor(rc.flags["sort-dir"], dir)
	return measure, dir, dir != ""
}

// topByDefault reports whether rc's own order answers p: "top 10 campaigns"
// names no measure, and a ranking with a row limit has a default one.
func (rc *reportCommand) topByDefault(p *reportParse) bool {
	for _, rank := range p.ranks {
		if rank != rankTop {
			return false
		}
	}
	return p.measureText == "" && rc.flags["sort"] != nil && rc.flags["limit"] != nil
}

// groupingFor is the flag and values that group rc's rows as p asks, or nil.
func (rc *reportCommand) groupingFor(p *reportParse) []string {
	for _, g := range rc.groupings {
		if len(p.dims) > 1 && !g.ValueList {
			continue
		}
		var vals []string
		for _, d := range p.dims {
			val := rc.valueFor(g, d)
			if val == "" {
				vals = nil
				break
			}
			if !containsString(vals, val) {
				vals = append(vals, val)
			}
		}
		if vals != nil {
			return append([]string{g.Name}, vals...)
		}
	}
	return nil
}

// valueFor is g's value for the first reading of d rc's text bears out.
func (rc *reportCommand) valueFor(g *flagInfo, d dimRef) string {
	for _, r := range d.readings {
		if (r.before != "" && !rc.bigrams[[2]string{r.before, firstWord(r.words)}]) ||
			(r.after != "" && !rc.bigrams[[2]string{lastWord(r.words), r.after}]) {
			continue
		}
		if val := flagValueFor(g, r.words); val != "" {
			return val
		}
		for _, w := range sortedKeys(reportGroupingWords) {
			if tokenJoin(w) != r.words {
				continue
			}
			if val := flagValueFor(g, tokenJoin(reportGroupingWords[w])); val != "" {
				return val
			}
		}
	}
	return ""
}

func firstWord(s string) string { return strings.Fields(s)[0] }
func lastWord(s string) string {
	f := strings.Fields(s)
	return f[len(f)-1]
}

// reportIntent is the command for a reporting request and its command line,
// or nil when the query is not one. The ranking breaks a tie between
// commands equally fit.
func reportIntent(tree commandTree, words []string, rankedOrder map[string]int, known func(string) bool) *reportChoice {
	rcs := reportCommandsOf(tree)
	if len(rcs) == 0 {
		return nil
	}
	v := buildReportVocab(tree, rcs, known)
	query := strings.Join(words, " ")
	window, total := accountTotal(query)
	if total {
		query = window
	}
	p := parseReport(query, v, searchClock(), total)
	if p == nil {
		if total {
			// Name the report but give no runnable line for another period.
			ch := ungroupedReport(tree, &reportParse{reportPath: reportTotalsCommand})
			if ch != nil {
				ch.try, ch.unreadWindow = "", window
			}
			return ch
		}
		return nil
	}
	if p.reportPath != "" {
		return ungroupedReport(tree, p)
	}
	type cand struct {
		rc    *reportCommand
		named bool
	}
	var cands []cand
	for _, rc := range rcs {
		named, ok := rc.accepts(p)
		if !ok || (!p.cue && len(named) == 0) {
			continue
		}
		cands = append(cands, cand{rc, len(named) > 0})
	}
	if len(cands) == 0 {
		return nil
	}
	order := func(path string) int {
		if i, ok := rankedOrder[path]; ok {
			return i
		}
		return len(rankedOrder) + 1
	}
	sort.SliceStable(cands, func(i, j int) bool {
		a, b := cands[i], cands[j]
		switch {
		case a.named != b.named:
			return a.named
		case a.rc.groupTasks != b.rc.groupTasks:
			return a.rc.groupTasks > b.rc.groupTasks
		case a.rc.pageTasks != b.rc.pageTasks:
			return a.rc.pageTasks > b.rc.pageTasks
		case order(a.rc.info.Path) != order(b.rc.info.Path):
			return order(a.rc.info.Path) < order(b.rc.info.Path)
		}
		return a.rc.info.Path < b.rc.info.Path
	})
	best := cands[0]
	ch := &reportChoice{rc: best.rc}
	ch.try, ch.reasons = best.rc.commandLine(p)
	return ch
}

// ungroupedReport checks the named command itself. Its period values may
// be a subset of the ones the other report commands take.
func ungroupedReport(tree commandTree, p *reportParse) *reportChoice {
	for i := range tree.Commands {
		c := &tree.Commands[i]
		if c.Path != p.reportPath || !searchable(c) {
			continue
		}
		rc := &reportCommand{info: c, flags: map[string]*flagInfo{}}
		for j := range c.Flags {
			rc.flags[c.Flags[j].Name] = &c.Flags[j]
		}
		if p.period != "" && flagValueFor(rc.flags["period"], p.period) == "" {
			return nil
		}
		if p.from != "" && (rc.flags["time-from"] == nil || rc.flags["time-to"] == nil) {
			return nil
		}
		ch := &reportChoice{rc: rc}
		ch.try, ch.reasons = rc.commandLine(p)
		return ch
	}
	return nil
}

// commandLine is the command line that answers p, and why each flag is set.
func (rc *reportCommand) commandLine(p *reportParse) (string, []string) {
	line := []string{rc.info.Path}
	var why []string
	set := func(flag, value, reason string) {
		line = append(line, "--"+flag, value)
		why = append(why, fmt.Sprintf("%s (--%s %s)", reason, flag, value))
	}
	if g := rc.groupingFor(p); g != nil {
		// A command whose tasks group by one of two equal flags shows that
		// one (report breakdown's --breakdown over its alias --group-by).
		flag := g[0]
		for _, t := range rc.info.Tasks {
			for f := range taskFlags(t.Run) {
				if f != flag && rc.flags[f] != nil && reportGroupingFlags[f] && strings.Join(rc.flags[f].AllowedValues, ",") == strings.Join(rc.flags[flag].AllowedValues, ",") {
					flag = f
				}
			}
		}
		var texts []string
		for _, d := range p.dims {
			texts = append(texts, fmt.Sprintf("%q", d.text))
		}
		set(flag, strings.Join(g[1:], ","), "grouped by "+strings.Join(texts, " and "))
	}
	if p.interval != "" {
		set(rc.interval.Name, flagValueFor(rc.interval, p.interval), fmt.Sprintf("per %q", p.intervalText))
	}
	if p.measure != nil {
		if s := measureValueFor(rc.flags["sort"], p.measure); s != "" {
			set("sort", s, fmt.Sprintf("measure %q", p.measureText))
			if len(p.ranks) > 0 {
				_, dir, _ := rc.orderFor(p) // accepts refused a command without one
				order := "highest first"
				if strings.EqualFold(dir, "asc") {
					order = "lowest first"
				}
				set("sort-dir", dir, fmt.Sprintf("%q: %s", strings.Join(p.rankText, " "), order))
			}
		} else if m := measureValueFor(rc.flags["metric"], p.measure); m != "" {
			set("metric", m, fmt.Sprintf("measure %q", p.measureText))
		} else {
			why = append(why, fmt.Sprintf("measure %q", p.measureText))
		}
	}
	if len(p.ranks) > 0 && rc.topByDefault(p) {
		why = append(why, fmt.Sprintf("%q: the command's own order", strings.Join(p.rankText, " ")))
	}
	if p.top > 0 {
		set("limit", strconv.Itoa(p.top), fmt.Sprintf("%d rows", p.top))
	}
	switch {
	case p.period != "":
		set("period", p.period, fmt.Sprintf("window %q", p.timeText))
	case p.from != "":
		line = append(line, "--time-from", p.from, "--time-to", p.to)
		why = append(why, fmt.Sprintf("window %q (--time-from %s --time-to %s)", p.timeText, p.from, p.to))
	}
	return strings.Join(line, " "), why
}

// recognizeReport is reportIntent over runSearch's ranking, which breaks
// ties, and its index: a window value splits into words the index knows.
func recognizeReport(tree commandTree, words []string, ranked []tableScore, ix *searchIndex) *reportChoice {
	order := map[string]int{}
	for i, r := range ranked {
		order[r.command] = i
	}
	return reportIntent(tree, words, order, func(w string) bool { return ix.has(w) || searchStopwordSet[w] })
}

// intentFirst puts the report's command first.
func intentFirst(ranked []tableScore, ch *reportChoice) []tableScore {
	first := tableScore{command: ch.rc.info.Path}
	out := []tableScore{first}
	for _, r := range ranked {
		if r.command == first.command {
			out[0] = r
			continue
		}
		out = append(out, r)
	}
	return out
}

// refuseWindowOrBuckets takes the confidence from an answer whose command
// line cannot carry the query's window or its two time buckets: a line
// without them would report another span's totals.
func refuseWindowOrBuckets(tree commandTree, a *searchAnswer, words []string, unread string) {
	first := a.Results[0].Command
	if unread != "" && takesAWindow(tree, first) {
		a.GoodMatch, a.unreadWindow = false, unread
		a.Hint = fmt.Sprintf("No --period value covers %q, so no command line here carries it. "+
			"The report commands take --period %s, or --time-from and --time-to (YYYY-MM-DD): "+
			"add the window as one of those, or ask again with one.",
			unread, strings.Join(sortedSetKeys(periodValuesOf(reportCommandsOf(tree))), ", "))
	}
	if b := twoBuckets(tree, words, first); b != nil {
		a.GoodMatch, a.buckets = false, b
		a.Hint = fmt.Sprintf("The query asks for more than one time bucket (%s), and --interval takes one: "+
			"ask again with one of them.", strings.Join(b, ", "))
	}
}

// timeWindow is a window a query names with a last or this word, an optional
// count and a unit ("last week", "past 3 days"): its token span, its words as
// written, and the --period value that names the same span, "" when none
// does.
type timeWindow struct {
	at, end int
	text    string
	period  string
}

// timeWindowsOf finds the windows in toks. A window maps to a period value
// only when the value names its count and unit exactly: last7 is seven days,
// never seven hours or weeks, and the values have no week or quarter
// (CLAUDE.md #4).
func timeWindowsOf(toks, written []string, periods map[string]bool) []timeWindow {
	var out []timeWindow
	for i := 0; i < len(toks); i++ {
		modified := i > 0 && reportWindowModifiers[toks[i-1]]
		if modified && periods[toks[i]] {
			out = append(out, timeWindow{at: i - 1, end: i + 1, text: strings.Join(written[i-1:i+1], " ")})
			continue
		}
		last, this := reportLastWords[toks[i]], reportThisWords[toks[i]]
		if !last && !this {
			continue
		}
		j, count := i+1, ""
		if j < len(toks) {
			count = reportWindowCounts[toks[j]]
			if isDigits(toks[j]) {
				count = toks[j]
			}
			if count != "" {
				j++
			}
		}
		if j >= len(toks) || !reportTimeUnits[toks[j]] {
			continue
		}
		var value string
		switch {
		case last && count != "" && toks[j] == stemWord("day"):
			value = "last" + count
		case count == "" && last:
			value = "last" + toks[j]
		case count == "" && this:
			value = "this" + toks[j]
		}
		start := i
		if modified {
			start--
		}
		if modified || !periods[value] {
			value = ""
		}
		out = append(out, timeWindow{at: start, end: j + 1, text: strings.Join(written[start:j+1], " "), period: value})
		i = j
	}
	return out
}

// bucketsOf are the different time buckets toks asks for, as written: one of
// intervals after a cue ("per day", unless "day of ...") or its adverb
// ("daily"), outside a window.
func bucketsOf(toks, written []string, intervals map[string]bool) []string {
	inWindow := map[int]bool{}
	for _, w := range timeWindowsOf(toks, written, nil) {
		for i := w.at; i < w.end; i++ {
			inWindow[i] = true
		}
	}
	var out []string
	seen := map[string]bool{}
	add := func(i int, iv string) {
		if !seen[iv] && !inWindow[i] {
			seen[iv] = true
			out = append(out, written[i])
		}
	}
	for i, t := range toks {
		if reportGroupCues[t] {
			j := i + 1
			for j < len(toks) && isReportStop(toks[j]) {
				j++
			}
			if j < len(toks) && intervals[toks[j]] && (j+1 >= len(toks) || toks[j+1] != "of") {
				add(j, toks[j])
			}
		}
		for iv := range intervals {
			if isBucketAdverb(t, iv) {
				add(i, iv)
			}
		}
	}
	return out
}

func isBucketAdverb(t, interval string) bool {
	return t == interval+"ly" || (interval == "day" && t == "daily")
}

// twoBuckets are the query's buckets when it asks for more than one and the
// command at path sets a bucket with --interval, which takes one.
func twoBuckets(tree commandTree, words []string, path string) []string {
	intervals := map[string]bool{}
	takes := false
	for _, rc := range reportCommandsOf(tree) {
		if rc.interval == nil {
			continue
		}
		takes = takes || rc.info.Path == path
		for _, s := range rc.interval.AllowedValues {
			intervals[tokenJoin(s)] = true
		}
	}
	if !takes {
		return nil
	}
	toks, written := searchTokensAsWritten(strings.Join(words, " "))
	if b := bucketsOf(toks, written, intervals); len(b) > 1 {
		return b
	}
	return nil
}

// periodValuesOf are the --period values the report commands take.
func periodValuesOf(rcs []*reportCommand) map[string]bool {
	out := map[string]bool{}
	for _, rc := range rcs {
		if f := rc.flags["period"]; f != nil {
			for _, p := range f.AllowedValues {
				out[p] = true
			}
		}
	}
	return out
}

// queryWindows reads the query's windows against the tree's period values,
// and the terms a command line may set a flag from: a word spent in a window
// ("month" in "this month") is not a bucket or another flag's value.
func queryWindows(tree commandTree, words []string, terms []string) (unread string, periods, lineTerms []string) {
	toks, written := searchTokensAsWritten(strings.Join(words, " "))
	windows := timeWindowsOf(toks, written, periodValuesOf(reportCommandsOf(tree)))
	inWindow, all := map[string]int{}, map[string]int{}
	for _, t := range toks {
		all[t]++
	}
	for _, w := range windows {
		if w.period == "" && unread == "" {
			unread = w.text
		}
		if w.period != "" && !containsString(periods, w.period) {
			periods = append(periods, w.period)
		}
		for _, t := range toks[w.at:w.end] {
			inWindow[t]++
		}
	}
	for _, t := range terms {
		if inWindow[t] == 0 || all[t] > inWindow[t] {
			lineTerms = append(lineTerms, t)
		}
	}
	return unread, periods, lineTerms
}

// withPeriod sets the query's one window on each command line that does not
// carry it and whose command takes it: a line without it reports the
// command's default span instead.
func withPeriod(tree commandTree, results []searchResult, periods []string) {
	if len(periods) != 1 {
		return // none, or a comparison of two
	}
	takes := map[string]string{}
	for _, rc := range reportCommandsOf(tree) {
		if v := flagValueFor(rc.flags["period"], periods[0]); v != "" {
			takes[rc.info.Path] = v
		}
	}
	for i := range results {
		r := &results[i]
		v, ok := takes[r.Command]
		if !ok || strings.Contains(r.Try+" ", " --period ") {
			continue
		}
		if r.Try == "" {
			r.Try = r.Command
		}
		r.Try += " --period " + v
	}
}

func sortedSetKeys(m map[string]bool) []string {
	out := make([]string, 0, len(m))
	for k := range m {
		out = append(out, k)
	}
	sort.Strings(out)
	return out
}

// takesAWindow reports whether the command at path takes --period or
// --time-from: one whose line could carry a window, so a line without the
// query's reports another span.
func takesAWindow(tree commandTree, path string) bool {
	for i := range tree.Commands {
		if tree.Commands[i].Path != path {
			continue
		}
		for _, f := range tree.Commands[i].Flags {
			if f.Name == "period" || f.Name == "time-from" {
				return true
			}
		}
	}
	return false
}
