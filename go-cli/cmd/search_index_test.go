package cmd

import (
	"strings"
	"testing"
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
