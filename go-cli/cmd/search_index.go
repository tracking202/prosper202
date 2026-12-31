package cmd

import (
	_ "embed"
	"encoding/binary"
	"fmt"
	"math"
	"sort"
	"strings"
	"sync"
)

// searchIndexFile is the table `p202 search` ranks commands with: for each
// word people use, how strongly it speaks for or against each command. It is
// built from the readable requests in searchdata/ by
// search_index_build_test.go, which also fails when the two disagree:
//
//	go test ./cmd -run TestSearchIndexIsCurrent -update-search-index
//
//go:embed search.idx
var searchIndexFile []byte

// The file, in order (numbers are unsigned varints unless said otherwise):
//
//	"P2SI" and a version byte
//	the value of one weight step, a little-endian float32
//	the number of commands, then each path without "p202 ", front-coded
//	the number of words, then for each word, sorted: the word, front-coded;
//	its rarity, one byte; the number of commands it has a weight for; for
//	each, the gap from the command before and the weight, a signed byte
//
// Front-coded: how many bytes it shares with the one before, how many
// follow, and those bytes.
const (
	searchIndexMagic   = "P2SI"
	searchIndexVersion = 1
	// rarityStep turns a word's rarity byte into its rarity.
	rarityStep = 1.0 / 80
	// unknownRarity is the rarity of a word the table does not have. It
	// speaks for no command and thins what the others say, so "clicks by
	// xyzzy" is a weaker answer than "clicks".
	unknownRarity = 2.0
	// queryScale is the length every request's words are scaled to, so a
	// long request scores on the same scale as a short one.
	queryScale = 10.0
)

type wordWeight struct {
	command int
	weight  float64
}

type indexWord struct {
	rarity  float64
	weights []byte // still packed: only a query's own words are unpacked
	n       int
}

type searchIndex struct {
	step     float64
	commands []string // full paths, "p202 ..."
	words    map[string]indexWord
}

// loadedSearchIndex is the embedded index, read once.
var loadedSearchIndex = sync.OnceValue(func() *searchIndex {
	ix, err := parseSearchIndex(searchIndexFile)
	if err != nil {
		// The file is built and checked with the program: this is a broken
		// build, not something a user did.
		panic(err)
	}
	return ix
})

type indexReader struct {
	b   []byte
	err error
}

func (r *indexReader) uint() int {
	v, n := binary.Uvarint(r.b)
	if n <= 0 || v > math.MaxInt32 {
		r.fail()
		return 0
	}
	r.b = r.b[n:]
	return int(v)
}

func (r *indexReader) take(n int) []byte {
	if n < 0 || n > len(r.b) {
		r.fail()
		return nil
	}
	out := r.b[:n]
	r.b = r.b[n:]
	return out
}

func (r *indexReader) fail() {
	if r.err == nil {
		r.err = fmt.Errorf("the search index is damaged, %d bytes from its end", len(r.b))
	}
	r.b = nil
}

func (r *indexReader) frontCoded(before string) string {
	shared, rest := r.uint(), r.uint()
	if shared > len(before) {
		r.fail()
		return ""
	}
	return before[:shared] + string(r.take(rest))
}

func parseSearchIndex(b []byte) (*searchIndex, error) {
	r := &indexReader{b: b}
	if string(r.take(len(searchIndexMagic))) != searchIndexMagic {
		return nil, fmt.Errorf("not a search index")
	}
	if v := r.take(1); r.err == nil && v[0] != searchIndexVersion {
		return nil, fmt.Errorf("search index version %d, this program reads %d", v[0], searchIndexVersion)
	}
	step := r.take(4)
	if r.err != nil {
		return nil, r.err
	}
	ix := &searchIndex{
		step:  float64(math.Float32frombits(binary.LittleEndian.Uint32(step))),
		words: map[string]indexWord{},
	}
	path := ""
	for i, n := 0, r.uint(); i < n && r.err == nil; i++ {
		path = r.frontCoded(path)
		ix.commands = append(ix.commands, "p202 "+path)
	}
	word := ""
	for i, n := 0, r.uint(); i < n && r.err == nil; i++ {
		word = r.frontCoded(word)
		w := indexWord{}
		if q := r.take(1); r.err == nil {
			w.rarity = float64(q[0]) * rarityStep
		}
		w.n = r.uint()
		start := r.b
		for k := 0; k < w.n && r.err == nil; k++ {
			r.uint()
			r.take(1)
		}
		w.weights = start[:len(start)-len(r.b)]
		ix.words[word] = w
	}
	if r.err == nil && len(r.b) != 0 {
		r.fail()
	}
	return ix, r.err
}

func (ix *searchIndex) has(word string) bool {
	_, ok := ix.words[word]
	return ok
}

// weightsOf unpacks the commands a word has a weight for.
func (ix *searchIndex) weightsOf(word string) []wordWeight {
	w := ix.words[word]
	r := &indexReader{b: w.weights}
	out := make([]wordWeight, 0, w.n)
	c := 0
	for k := 0; k < w.n; k++ {
		c += r.uint()
		v := r.take(1)
		if r.err != nil || c >= len(ix.commands) {
			return out
		}
		out = append(out, wordWeight{command: c, weight: float64(int8(v[0])) * ix.step})
	}
	return out
}

// tableScore is one command's answer to a request.
type tableScore struct {
	command string
	score   float64
	// words are the request's words that speak for the command, each with
	// how much of the score it gave.
	words map[string]float64
}

// score ranks every command for a request's words, best first: each word adds
// its weight for the command, a rare word more than a common one.
func (ix *searchIndex) score(words []string) []tableScore {
	length := 0.0
	seen := map[string]bool{}
	var known []string
	for _, w := range words {
		if seen[w] {
			continue
		}
		seen[w] = true
		rarity := unknownRarity
		if iw, ok := ix.words[w]; ok {
			known = append(known, w)
			rarity = iw.rarity
		} else if strings.HasPrefix(w, "by:") || w[0] <= '9' {
			continue // the word itself counts already; an id is no word
		}
		length += rarity * rarity
	}
	out := make([]tableScore, len(ix.commands))
	for i, c := range ix.commands {
		out[i] = tableScore{command: c}
	}
	for _, w := range known {
		x := ix.words[w].rarity * queryScale / math.Sqrt(length)
		for _, ww := range ix.weightsOf(w) {
			s := &out[ww.command]
			s.score += x * ww.weight
			if ww.weight > 0 {
				if s.words == nil {
					s.words = map[string]float64{}
				}
				s.words[w] = x * ww.weight
			}
		}
	}
	sort.SliceStable(out, func(i, j int) bool { return out[i].score > out[j].score })
	return out
}
