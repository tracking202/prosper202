package cmd

import (
	"reflect"
	"strings"
	"testing"
)

// A request that opens with an action wants a command that does it; one that
// opens with a look-up verb, or names the action later, says no such thing.
func TestQueryFitReadsTheOpeningAction(t *testing.T) {
	setTestHome(t, t.TempDir())
	c := buildBM25FCorpus(buildCommandTree(rootCmd))
	ratio := func(query, does, other string) float64 {
		with := c.queryFit(searchQueryTerms(strings.Fields(query)), false)
		without := c.queryFit(searchQueryTerms(append([]string{"zzz"}, strings.Fields(query)...)), false)
		return (with[does] / without[does]) / (with[other] / without[other])
	}
	for query, commands := range map[string][2]string{
		"delete zzz": {"p202 campaign delete", "p202 campaign list"},
		"remove zzz": {"p202 campaign delete", "p202 campaign list"}, // a synonym
		"add zzz":    {"p202 rotator create", "p202 rotator delete"},
	} {
		if r := ratio(query, commands[0], commands[1]); r < 1.2 {
			t.Errorf("%q: %s gains %.2f on %s, want about %.1f", query, commands[0], r, commands[1], 1+actionWeight)
		}
	}
	if r := ratio("check zzz", "p202 landing-page check", "p202 campaign delete"); r > 1.1 {
		t.Errorf("\"check\" was read as an action: %.2f", r)
	}
	actions := c.commandActions()
	for _, a := range []string{"create", "delete", "update", "import"} {
		if !actions[a] {
			t.Errorf("%q is not read as an action", a)
		}
	}
	for v := range lookVerbs {
		if actions[v] {
			t.Errorf("%q, a look-up verb, is read as an action", v)
		}
	}
}

// "by" and "per" ask for a breakdown, so a page the grouping names is less
// like the request than its words alone make it.
func TestQueryFitCountsAGroupingAsAWord(t *testing.T) {
	setTestHome(t, t.TempDir())
	c := buildBM25FCorpus(buildCommandTree(rootCmd))
	terms := searchQueryTerms(strings.Fields("clicks campaign"))
	plain, grouped := c.queryFit(terms, false), c.queryFit(terms, true)
	if !(grouped["p202 campaign list"] < plain["p202 campaign list"]) {
		t.Errorf("campaign list fits a grouped request %.3f, an ungrouped one %.3f", grouped["p202 campaign list"], plain["p202 campaign list"])
	}
	if len(terms) != 2 {
		t.Errorf("the request's own words changed: %v", terms)
	}
}

// phraseLikeness is 1 for the phrase itself, falls with each word either side
// has alone, and is 0 with nothing shared.
func TestPhraseLikeness(t *testing.T) {
	setTestHome(t, t.TempDir())
	c := buildBM25FCorpus(buildCommandTree(rootCmd))
	var d *rankDoc
	for i := range c.docs {
		if c.docs[i].key == "p202 campaign clone" {
			d = &c.docs[i]
		}
	}
	like := func(q string) float64 { return c.phraseLikeness(d, searchQueryTerms(strings.Fields(q))) }
	whole, more, less, none := like("duplicate a campaign"), like("duplicate a campaign tomorrow"), like("campaign"), like("webhook secret")
	if whole < 0.999 || !(whole > more && more > less && less > none) || none != 0 {
		t.Errorf("whole %.2f, one word more %.2f, one word fewer %.2f, unrelated %.2f", whole, more, less, none)
	}
}

// A phrase's inflected word is indexed in the form the help has, or a query
// for "import" would miss it and "imported" would stop folding.
func TestPhrasesAreFoldedToTheHelpsWords(t *testing.T) {
	c := &rankCorpus{bm25f: true}
	d := rankDoc{key: "p202 x"}
	d.add(sfSummary, searchTokens("Import a file"), nil)
	d.add(sfPhrase, []string{"import", "imported", "yesterday"}, fixedLabel("task", true))
	d.groups = []searchGroup{{tokens: []string{"imported", "yesterday"}}}
	c.docs = append(c.docs, d)
	c.finish()
	if got := c.docs[0].fields[sfPhrase]; !reflect.DeepEqual(got, map[string]int{"import": 2, "yesterday": 1}) {
		t.Errorf("phrase words %v", got)
	}
	if got := c.docs[0].groups[0].tokens; !reflect.DeepEqual(got, []string{"import", "yesterday"}) {
		t.Errorf("group %v", got)
	}
	if c.vocab["imported"] {
		t.Error(`"imported" is still a word of its own`)
	}
}
