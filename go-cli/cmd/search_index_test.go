package cmd

import (
	"net/netip"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"testing"

	"p202/internal/eval"
)

// A damaged file is an error, never a panic or a quietly shorter table.
func TestParseSearchIndexRefusesADamagedFile(t *testing.T) {
	whole := searchIndexFile
	if _, err := parseSearchIndex(whole); err != nil {
		t.Fatal(err)
	}
	for n := 0; n < len(whole); n += 1 + n/40 {
		if _, err := parseSearchIndex(whole[:n]); err == nil {
			t.Fatalf("the first %d of %d bytes read as a whole index", n, len(whole))
		}
	}
	for name, b := range map[string][]byte{
		"a byte too many": append(append([]byte{}, whole...), 0),
		"another version": append([]byte(searchIndexMagic+"\x02"), whole[len(searchIndexMagic)+1:]...),
		"another file":    append([]byte("P2SX"), whole[len(searchIndexMagic):]...),
	} {
		if _, err := parseSearchIndex(b); err == nil {
			t.Errorf("%s: read as an index", name)
		}
	}
}

// A search ends in the same order every time, and a command the program does
// not have is not an answer.
func TestSearchIndexScoresEveryCommandOnce(t *testing.T) {
	ix := loadedSearchIndex()
	a, b := ix.score(searchWords("clicks per campaign")), ix.score(searchWords("clicks per campaign"))
	seen := map[string]bool{}
	for i := range a {
		if a[i].command != b[i].command || a[i].score != b[i].score {
			t.Fatalf("result %d differs between two runs: %v, %v", i, a[i], b[i])
		}
		if seen[a[i].command] {
			t.Errorf("%s is ranked twice", a[i].command)
		}
		seen[a[i].command] = true
	}
	for _, c := range searchIndexCommands() {
		if !seen[c] {
			t.Errorf("%s is not in the index", c)
		}
	}
}

// minSearchExamples is how many ways of asking a command needs before the
// table can place it.
const minSearchExamples = 12

func TestEveryCommandHasSearchExamples(t *testing.T) {
	count := map[string]int{}
	none := 0
	for _, e := range readSearchExamples(t) {
		if len(e.commands) == 0 {
			none++
		}
		for _, c := range e.commands {
			count[c]++
		}
	}
	for _, c := range searchIndexCommands() {
		if count[c] < minSearchExamples {
			group := strings.Fields(c)[1]
			t.Errorf("%s has %d example requests, want at least %d: write ways people would ask for it under [%s] in go-cli/cmd/searchdata/%s.txt, then rebuild the index from go-cli/: %s",
				c, count[c], minSearchExamples, strings.TrimPrefix(c, "p202 "), group, searchIndexUpdateLine)
		}
	}
	if none < 500 {
		t.Errorf("%d requests no command does, want at least 500: without them search is sure of everything", none)
	}
}

// documentationNetworks are the addresses set aside for examples, which belong
// to nobody (RFC 5737, RFC 3849).
var documentationNetworks = []netip.Prefix{
	netip.MustParsePrefix("192.0.2.0/24"),
	netip.MustParsePrefix("198.51.100.0/24"),
	netip.MustParsePrefix("203.0.113.0/24"),
	netip.MustParsePrefix("2001:db8::/32"),
}

var addressLike = regexp.MustCompile(`(?i)[0-9]+(?:\.[0-9]+){3}|[0-9a-f]*:[0-9a-f:]*:[0-9a-f:.]*`)

// realAddresses are the IP addresses in text that may be somebody's.
func realAddresses(text string) []string {
	var out []string
	for _, w := range addressLike.FindAllString(text, -1) {
		a, err := netip.ParseAddr(strings.TrimRight(w, "."))
		if err != nil {
			continue
		}
		example := false
		for _, p := range documentationNetworks {
			example = example || p.Contains(a)
		}
		if !example {
			out = append(out, w)
		}
	}
	return out
}

func TestSearchExamplesNameNobodysAddress(t *testing.T) {
	for text, want := range map[string]int{
		"block 8.8.8.8":                     1,
		"block 45.83.12.0/24, and 10.0.0.1": 2,
		"block 2606:4700::1111.":            1,
		"block ::ffff:8.8.8.8":              1,
		"block 192.0.2.9 and 2001:db8::/48": 0,
		"version 1.9.81 at 10:30:00":        0,
	} {
		if got := realAddresses(text); len(got) != want {
			t.Errorf("%q: %q, want %d", text, got, want)
		}
	}
	read := 0
	for _, e := range readSearchExamples(t) {
		read++
		if got := realAddresses(e.text); len(got) > 0 {
			t.Errorf("%s: %q: use 192.0.2.0/24, 198.51.100.0/24, 203.0.113.0/24 or 2001:db8::/32", e.where, got)
		}
	}
	if read < 20_000 {
		t.Fatalf("%d example requests read", read)
	}
}

// The requests no command does are a check on the table, so it does not learn
// from them.
func TestSearchChecksAreNotExamples(t *testing.T) {
	b, err := os.ReadFile(filepath.Join("testdata", "search_no_command.txt"))
	if err != nil {
		t.Fatal(err)
	}
	checks := map[string]bool{}
	for _, q := range strings.Split(string(b), "\n") {
		if q != "" && !strings.HasPrefix(q, "#") {
			checks[strings.Join(searchTokens(q), " ")] = true
		}
	}
	if len(checks) < 70 {
		t.Fatalf("%d requests read", len(checks))
	}
	for _, e := range readSearchExamples(t) {
		if checks[strings.Join(searchTokens(e.text), " ")] {
			t.Errorf("%s: %q is in testdata/search_no_command.txt", e.where, e.text)
		}
	}
}

// "Goal 1" and "goal 2" ask the same thing, and "campaign 7" is one campaign,
// not the Campaigns page.
func TestSearchReadsEveryNumberAsANumber(t *testing.T) {
	tree := buildCommandTree(rootCmd)
	for _, thing := range []string{"campaign", "goal", "tracker"} {
		for _, n := range []string{"1", "2", "7", "90417"} {
			if a := runSearch(tree, []string{thing, n}, 1); len(a.Results) == 0 || a.Results[0].Command != "p202 "+thing+" get" || len(a.UnknownTerms) > 0 {
				t.Errorf("%s %s: %+v, unknown %v", thing, n, a.Results, a.UnknownTerms)
			}
		}
	}
}

// Every command's own words are in the table, so its name finds it.
func TestSearchKnowsEveryCommandsName(t *testing.T) {
	tree := buildCommandTree(rootCmd)
	ix := loadedSearchIndex()
	for _, c := range searchIndexCommands() {
		for _, w := range searchWords(c) {
			if _, ok := foldTerm(ix, w); !ok {
				t.Errorf("%s: %q is an unknown word", c, w)
			}
		}
		name := strings.Fields(strings.TrimPrefix(c, "p202 "))
		found := false
		for _, r := range runSearch(tree, name, 5).Results {
			found = found || r.Command == c
		}
		if !found {
			t.Errorf("%s is not among the first five for its own name", c)
		}
	}
}

// A page no command does is refused by its name, not by a word it shares.
func TestSearchRefusesAPageOnlyByItsName(t *testing.T) {
	tree := buildCommandTree(rootCmd)
	for _, q := range []string{"help", "Home", "the help page", "upgrade", "upgrade prosper202"} {
		if a := runSearch(tree, strings.Fields(q), 1); a.notInCLI == nil {
			t.Errorf("%q names a page no command does: %+v", q, a.Results)
		}
	}
	for i := range tree.NotInCLI {
		for _, name := range append(append([]string{}, tree.NotInCLI[i].UIPages...), tree.NotInCLI[i].Phrases...) {
			_, label := splitPage(name)
			for _, q := range []string{label, "the " + label + " page"} {
				if a := runSearch(tree, strings.Fields(q), 1); a.notInCLI != &tree.NotInCLI[i] {
					t.Errorf("%q does not say that no command does it: %+v", q, a.Results)
				}
			}
		}
	}
	for _, q := range []string{"help me find losing keywords", "home page stats", "how do i upgrade a customer's plan"} {
		if a := runSearch(tree, strings.Fields(q), 1); a.notInCLI != nil || len(a.Results) == 0 {
			t.Errorf("%q was refused as a page", q)
		}
	}
	if a := runSearch(tree, []string{"Test", "Planner"}, 1); !a.named || len(a.UnknownTerms) > 0 || quietRefusal(a) != "" {
		t.Errorf("a page's own name: named %v, unknown %v, %q", a.named, a.UnknownTerms, quietRefusal(a))
	}
}

// The example requests hold no copy of a request the tests judge search by.
func TestSearchExamplesAreNotTheTests(t *testing.T) {
	plain := func(s string) string { return strings.Join(searchTokens(s), " ") }
	in := map[string]string{}
	for _, e := range readSearchExamples(t) {
		if strings.HasPrefix(e.text, "#") {
			t.Errorf("%s: a comment would be learned as a request", e.where)
		}
		in[plain(e.text)] = e.where
	}
	var judged []string
	for _, c := range searchHeldOutTasks {
		judged = append(judged, c.query)
	}
	b, err := os.ReadFile(filepath.Join("testdata", "search_no_command.txt"))
	if err != nil {
		t.Fatal(err)
	}
	judged = append(judged, strings.Split(string(b), "\n")...)
	cases, err := eval.LoadCases(repoPath("tests", "fixtures", "agent-eval", "cases"))
	if err != nil {
		t.Fatal(err)
	}
	for _, c := range cases {
		judged = append(judged, c.Ask)
	}
	for _, q := range judged {
		if where, ok := in[plain(q)]; ok && plain(q) != "" {
			t.Errorf("%s: %q is a test's own request", where, q)
		}
	}
}

// A word some command has in its own text is not one "no command mentions".
func TestSearchKnowsTheWordsCommandsUse(t *testing.T) {
	tree := buildCommandTree(rootCmd)
	if a := runSearch(tree, strings.Fields("set the account currency to jpy"), 3); len(a.UnknownTerms) > 0 {
		t.Errorf("unknown: %v", a.UnknownTerms)
	}
	if a := runSearch(tree, strings.Fields("clicks by xyzzy"), 3); len(a.UnknownTerms) != 1 || a.UnknownTerms[0] != "xyzzy" {
		t.Errorf("unknown: %v, want xyzzy", a.UnknownTerms)
	}
}
