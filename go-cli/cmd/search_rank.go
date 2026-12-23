package cmd

import (
	"fmt"
	"strings"
)

// The ranking behind `p202 search`: one table of words by commands
// (search_index.go), learned ahead of time from thousands of ways of asking
// for each command (searchdata/). A request's score for a command is the sum
// of its words' weights for it, so a word can speak against a command as well
// as for it, and wording no help text uses counts.
//
// The method is multinomial logistic regression over the request's words,
// done before the search, so that a search only adds numbers up, as learned
// sparse retrieval does with its term weights (uniCOIL, arXiv 2106.14807).
// Tried and left out, since none changed the first result more often than
// training again from another starting order did: word pairs, letter n-grams,
// pretrained word vectors, a hidden layer, and BM25 over the help text.
//
// What the table does not decide:
//   - a query that is a UI page or a task phrase word for word is that task;
//   - keepActionInCharge (search_action.go): a request that only adds a
//     thing, or says not to delete one, is never answered with a delete first;
//   - the reasons, the coverage and the command line offered with a result
//     are read from the command's own text, below.

type searchFieldID int

const (
	sfName searchFieldID = iota
	sfParent
	sfSummary
	sfDescription
	sfContext
	sfValues
	sfPage
	sfSection
	sfPhrase
	numSearchFields
)

// reasonWeight is how much a match in each field says, for choosing which
// one to name. A match through a synonym says a little less.
var reasonWeight = [numSearchFields]float64{
	sfName: 8, sfParent: 4, sfSummary: 5, sfDescription: 2, sfContext: 0.5,
	sfValues: 3, sfPage: 10, sfSection: 1, sfPhrase: 8,
}

const synonymWeight = 0.8

// searchGroup is a page label or task phrase: its words, and the task's
// command line it stands for.
type searchGroup struct {
	run    string
	tokens []string
	// section is a page's UI section ("Setup" of "Setup › Landing Pages"),
	// which a query may name with the page.
	section []string
}

type flagValue struct{ flag, value string }

type matchLabel struct {
	text       string
	structural bool
}

// commandText is what a command says about itself, word by word, with where
// each word came from: its name, help, flags, UI pages and task phrases.
type commandText struct {
	fields [numSearchFields]map[string]int
	labels [numSearchFields]map[string]matchLabel
	groups []searchGroup
	values []flagValue
	// slots maps a flag to the list of values it takes: flags taking the
	// same list are one choice (report breakdown's --group-by is an alias
	// for --breakdown), and setting one sets them all.
	slots map[string]string
}

func textOf(c *commandInfo, shorts map[string]string) *commandText {
	d := &commandText{}
	commandFields(d, c, shorts)
	taskFieldsOf(d, c.Tasks)
	return d
}

func (d *commandText) add(f searchFieldID, toks []string, label func(tok string) matchLabel) {
	if d.fields[f] == nil {
		d.fields[f] = map[string]int{}
		d.labels[f] = map[string]matchLabel{}
	}
	for _, t := range toks {
		d.fields[f][t]++
		if _, ok := d.labels[f][t]; !ok && label != nil {
			d.labels[f][t] = label(t)
		}
	}
}

func fixedLabel(text string, structural bool) func(string) matchLabel {
	return func(string) matchLabel { return matchLabel{text: text, structural: structural} }
}

// commandFields reads a command: its name and
// aliases, parents, descriptions, the flags (names, help, the groups above
// it) and the values its flags take.
func commandFields(d *commandText, c *commandInfo, shorts map[string]string) {
	words := strings.Fields(c.Path)[1:]
	leaf := words[len(words)-1]
	d.add(sfName, searchTokens(leaf), fixedLabel(fmt.Sprintf("command name %q", leaf), true))
	for _, a := range c.Aliases {
		d.add(sfName, searchTokens(a), fixedLabel(fmt.Sprintf("alias %q", a), true))
	}
	d.add(sfParent, searchTokens(strings.Join(words[:len(words)-1], " ")), func(tok string) matchLabel {
		return matchLabel{text: fmt.Sprintf("under %q", strings.Join(words[:len(words)-1], " ")), structural: true}
	})
	d.add(sfSummary, searchTokens(c.Short), fixedLabel("description", false))
	d.add(sfDescription, searchTokens(c.Long), fixedLabel("long description", false))

	var context []string
	contextLabels := map[string]matchLabel{}
	for i := 0; i < len(words)-1; i++ {
		parent := "p202 " + strings.Join(words[:i+1], " ")
		context = append(context, shorts[parent])
		for _, t := range searchTokens(shorts[parent]) {
			if _, ok := contextLabels[t]; !ok {
				contextLabels[t] = matchLabel{text: fmt.Sprintf("%q's description", parent), structural: false}
			}
		}
	}
	for _, f := range c.Flags {
		context = append(context, f.Name+" "+f.Usage)
		for _, t := range searchTokens(f.Name) {
			if l, ok := contextLabels[t]; !ok || !l.structural {
				contextLabels[t] = matchLabel{text: "flag --" + f.Name, structural: true}
			}
		}
		for _, t := range searchTokens(f.Usage) {
			if _, ok := contextLabels[t]; !ok {
				contextLabels[t] = matchLabel{text: "--" + f.Name + " help", structural: false}
			}
		}
	}
	d.add(sfContext, searchTokens(strings.Join(context, " ")), func(tok string) matchLabel { return contextLabels[tok] })

	var values []string
	valueLabels := map[string]matchLabel{}
	d.slots = map[string]string{}
	for _, f := range c.Flags {
		if len(f.AllowedValues) > 0 {
			d.slots[f.Name] = strings.Join(f.AllowedValues, ",")
		}
	}
	for _, f := range c.Flags {
		vs := append(append([]string{}, f.AllowedValues...), sortedKeys(f.ValueAliases)...)
		for _, v := range vs {
			values = append(values, v)
			d.values = append(d.values, flagValue{flag: f.Name, value: v})
			for _, t := range searchTokens(v) {
				if _, ok := valueLabels[t]; !ok {
					valueLabels[t] = matchLabel{text: fmt.Sprintf("--%s accepts %s", f.Name, v), structural: true}
				}
			}
		}
	}
	d.add(sfValues, searchTokens(strings.Join(values, " ")), func(tok string) matchLabel { return valueLabels[tok] })
}

// taskFieldsOf indexes tasks' pages, sections and phrases on d, and records
// their groups.
func taskFieldsOf(d *commandText, tasks []taskInfo) {
	for _, t := range tasks {
		var grps []searchGroup
		for _, p := range t.UIPages {
			section, label := splitPage(p)
			toks := meaningfulTokens(label)
			d.add(sfPage, toks, fixedLabel(fmt.Sprintf("UI page %q", p), true))
			grp := searchGroup{run: t.Run, tokens: toks}
			if section != "" {
				grp.section = meaningfulTokens(section)
			}
			grps = append(grps, grp)
			if section != "" {
				d.add(sfSection, meaningfulTokens(section), fixedLabel(fmt.Sprintf("UI section %q", section), true))
			}
		}
		for _, ph := range t.Phrases {
			toks := meaningfulTokens(ph)
			d.add(sfPhrase, toks, fixedLabel(fmt.Sprintf("task %q", ph), true))
			grps = append(grps, searchGroup{run: t.Run, tokens: toks})
		}
		d.groups = append(d.groups, grps...)
	}
}

// reason says where a command's own text has a query word, or a synonym of
// it: the strongest structural place (a name, alias, flag, value, page or
// phrase) when there is one, else the strongest prose; "" when nowhere.
func (d *commandText) reason(q string) string {
	type place struct {
		label matchLabel
		form  string
		score float64
	}
	var best [2]*place // structural, prose
	for i, form := range append([]string{q}, searchSynonyms[q]...) {
		weight := 1.0
		if i > 0 {
			weight = synonymWeight
		}
		for f := searchFieldID(0); f < numSearchFields; f++ {
			l := d.labels[f][form]
			if d.fields[f][form] == 0 || l.text == "" {
				continue
			}
			p := &place{label: l, form: form, score: reasonWeight[f] * weight * float64(d.fields[f][form])}
			k := 1
			if l.structural {
				k = 0
			}
			if best[k] == nil || p.score > best[k].score {
				best[k] = p
			}
		}
	}
	p := best[0]
	if p == nil {
		p = best[1]
	}
	if p == nil {
		return ""
	}
	out := p.label.text
	if !p.label.structural {
		out = fmt.Sprintf("%s mentions %q", p.label.text, p.form)
	}
	if p.form != q {
		out += fmt.Sprintf(" (for %q)", q)
	}
	return out
}

// taskLine is the command line of the task the query names, a page or phrase
// of the command's, "" when it names none.
func (d *commandText) taskLine(terms []string) string {
	set := termSetOf(terms)
	run := ""
	var named []string
	for _, g := range d.groups {
		if coveredBy(g.tokens, set) && (named == nil || namedFirst(g.tokens, named, terms)) {
			run, named = g.run, g.tokens
		}
	}
	return run
}

// searchable leaves out groups, which run nothing, and search itself, whose
// help quotes the synonyms and so would match every query that uses one.
func searchable(c *commandInfo) bool {
	return c.Runnable && c.Path != "p202 search"
}

// coveredBy reports whether every word of a page or phrase is one of the
// query's words, or a synonym of one, with at least one word as written:
// "realtime traffic" names "realtime clicks", but "click" alone does not name
// the Visitors page through a synonym, nor "referrer" the Referers page.
func coveredBy(group []string, terms map[string]bool) bool {
	if len(group) == 0 {
		return false
	}
	exact := false
	for _, tok := range group {
		if terms[tok] {
			exact = true
			continue
		}
		found := false
		for _, syn := range searchSynonyms[tok] {
			if terms[syn] {
				found = true
				break
			}
		}
		if !found {
			return false
		}
	}
	return exact
}

// namedFirst reports whether group a should supply the command line over b:
// the longer of two named groups, and of two as long, the one the query
// names first ("which IP addresses clicked on my keyword" is a breakdown by
// IP, not by keyword).
func namedFirst(a []string, b []string, terms []string) bool {
	if len(a) != len(b) {
		return len(a) > len(b)
	}
	return firstPosition(a, terms) < firstPosition(b, terms)
}

func firstPosition(group, terms []string) int {
	best := len(terms)
	for i, t := range terms {
		if containsString(group, t) && i < best {
			best = i
		}
	}
	return best
}

// tryLine is the command line to offer: the named task's line, then a flag
// value for each query word it does not already set, one flag per word.
func tryLine(key, run string, values []flagValue, slots map[string]string, terms []string, termSet map[string]bool) string {
	base := run
	if base == "" {
		base = key
	}
	set := taskFlags(base)
	setSlots := map[string]bool{}
	for f := range set {
		if s := slots[f]; s != "" {
			setSlots[s] = true
		}
	}
	// One flag per word, and a word the task's line already sets a flag to
	// is spent: another flag that takes the same word is not set to it too.
	used := map[string]bool{}
	fields := strings.Fields(run)
	for i := 0; i+1 < len(fields); i++ {
		if strings.HasPrefix(fields[i], "--") && !strings.HasPrefix(fields[i+1], "-") {
			for _, t := range searchTokens(fields[i+1]) {
				used[t] = true
			}
		}
	}
	for _, t := range terms {
		if used[t] {
			continue
		}
		for _, fv := range values {
			vt := searchTokens(fv.value)
			if set[fv.flag] || setSlots[slots[fv.flag]] || len(vt) == 0 || !containsString(vt, t) {
				continue
			}
			all := true
			for _, x := range vt {
				all = all && termSet[x]
			}
			if !all {
				continue
			}
			base += " --" + fv.flag + " " + fv.value
			set[fv.flag] = true
			if s := slots[fv.flag]; s != "" {
				setSlots[s] = true
			}
			for _, x := range vt {
				used[x] = true
			}
			break
		}
	}
	if base == key {
		return ""
	}
	return base
}

func termSetOf(terms []string) map[string]bool {
	s := map[string]bool{}
	for _, t := range terms {
		s[t] = true
	}
	return s
}

// namesAGroupExactly is whether the query's words are, as a set, exactly one
// of the document's pages or phrases (a page with or without its UI
// section): the query names that task, nothing more and nothing less.
func namesAGroupExactly(d *commandText, terms map[string]bool) bool {
	if d == nil {
		return false
	}
	same := func(words []string) bool {
		set := map[string]bool{}
		for _, w := range words {
			set[w] = true
		}
		if len(set) != len(terms) {
			return false
		}
		for w := range set {
			if !terms[w] {
				return false
			}
		}
		return true
	}
	for _, g := range d.groups {
		if same(g.tokens) || (len(g.section) > 0 && same(append(append([]string{}, g.tokens...), g.section...))) {
			return true
		}
	}
	return false
}

// namesAGroup reports whether the query names one of the pages or phrases in
// full.
func (d *commandText) namesAGroup(terms map[string]bool) bool {
	for _, g := range d.groups {
		if coveredBy(g.tokens, terms) {
			return true
		}
	}
	return false
}
