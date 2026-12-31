package cmd

import (
	"bytes"
	"encoding/binary"
	"flag"
	"fmt"
	"math"
	"os"
	"path/filepath"
	"runtime"
	"sort"
	"strings"
	"sync"
	"testing"
)

// The search index is built here, in a test file, so that the trainer never
// ships: the program carries only search.idx. searchdata/ holds one file per
// command group; under "[report losers]" (or "[a | b]" where two commands
// answer equally well) each line is one way to ask for it. Requests no
// command does are under "[NONE]".

var updateSearchIndex = flag.Bool("update-search-index", false, "rebuild search.idx from searchdata/")

const noCommand = "NONE"

type searchExample struct {
	commands []string // none for a request no command does
	text     string
	where    string
}

func readSearchExamples(t testing.TB) []searchExample {
	t.Helper()
	files, err := filepath.Glob(filepath.Join("searchdata", "*.txt"))
	if err != nil || len(files) == 0 {
		t.Fatalf("no searchdata files (%v)", err)
	}
	sort.Strings(files)
	var out []searchExample
	for _, f := range files {
		b, err := os.ReadFile(f)
		if err != nil {
			t.Fatal(err)
		}
		var commands []string
		started := false
		for i, line := range strings.Split(string(b), "\n") {
			line = strings.TrimSpace(line)
			where := fmt.Sprintf("%s:%d", f, i+1)
			switch {
			case line == "":
			case strings.HasPrefix(line, "[") && strings.HasSuffix(line, "]"):
				started, commands = true, nil
				if name := line[1 : len(line)-1]; name != noCommand {
					for _, c := range strings.Split(name, "|") {
						commands = append(commands, "p202 "+strings.TrimSpace(c))
					}
				}
			case !started:
				t.Fatalf("%s: a request before the first [command]", where)
			default:
				out = append(out, searchExample{commands: commands, text: line, where: where})
			}
		}
	}
	return out
}

// Training: multinomial logistic regression over a request's words, by Adam
// in minibatches. Every step below gives the same bits on every machine: no
// map is ranged over, work is split between goroutines only where the parts
// do not touch, and each product is converted before it is added, which
// forbids the fused multiply-add some processors would use.
const (
	trainEpochs    = 15
	trainBatch     = 1024
	trainRate      = 0.2
	trainDecay     = 3e-4
	trainMinCount  = 2
	maxIndexWeight = 100_000
)

// expNeg is e**x for x <= 0, by the same steps everywhere (math.Exp is
// assembly on some processors).
func expNeg(x float64) float64 {
	if x < -60 {
		return 0
	}
	n := math.Floor(float64(x*math.Log2E) + 0.5)
	r := x - float64(n*math.Ln2)
	sum, term := 1.0, 1.0
	for k := 1; k <= 14; k++ {
		term = float64(term*r) / float64(k)
		sum += term
	}
	return math.Ldexp(sum, int(n))
}

// eachTrainingPart runs f over [0, n) in parallel parts.
func eachTrainingPart(n int, f func(lo, hi int)) {
	parts := runtime.GOMAXPROCS(0)
	size := (n + parts - 1) / parts
	var wg sync.WaitGroup
	for lo := 0; lo < n; lo += size {
		wg.Add(1)
		go func(lo, hi int) {
			defer wg.Done()
			f(lo, hi)
		}(lo, min(lo+size, n))
	}
	wg.Wait()
}

type trainTerm struct {
	word int
	x    float32
}

// buildSearchIndex trains the table on the examples and packs it.
func buildSearchIndex(commands []string, examples []searchExample) ([]byte, error) {
	commands = append([]string{}, commands...)
	sort.Strings(commands)
	column := map[string]int{}
	for i, c := range commands {
		column[c] = i
	}
	texts := make([][]string, len(examples))
	count := map[string]int{}
	for i, e := range examples {
		texts[i] = distinct(searchWords(e.text))
		for _, w := range texts[i] {
			count[w]++
		}
	}
	named := map[string]bool{} // a command's own name counts from its first use
	for _, c := range commands {
		for _, w := range searchWords(c) {
			named[w] = true
		}
	}
	var words []string
	for w, n := range count {
		if n >= trainMinCount || named[w] {
			words = append(words, w)
		}
	}
	sort.Strings(words)
	number := map[string]int{}
	rarity := make([]byte, len(words))
	for i, w := range words {
		number[w] = i
		r := math.Sqrt(math.Log(float64(len(examples)) / float64(count[w])))
		rarity[i] = byte(max(1, min(255, math.Round(r/rarityStep))))
	}
	rows := make([][]trainTerm, len(examples))
	targets := make([][]int, len(examples))
	for i, e := range examples {
		length := 0.0
		for _, w := range texts[i] {
			if k, ok := number[w]; ok {
				r := float64(rarity[k]) * rarityStep
				length += float64(r * r)
				rows[i] = append(rows[i], trainTerm{word: k, x: float32(r)})
			}
		}
		for j := range rows[i] {
			rows[i][j].x = float32(float64(rows[i][j].x) * queryScale / math.Sqrt(length))
		}
		for _, c := range e.commands {
			k, ok := column[c]
			if !ok {
				return nil, fmt.Errorf("%s: %q is not a command search can answer with", e.where, c)
			}
			targets[i] = append(targets[i], k)
		}
	}
	w := train(rows, targets, len(words), len(commands))
	return packSearchIndex(commands, words, rarity, w), nil
}

func train(rows [][]trainTerm, targets [][]int, nWords, nCommands int) []float32 {
	w := make([]float32, nWords*nCommands)
	m := make([]float32, len(w))
	v := make([]float32, len(w))
	order := make([]int, len(rows))
	for i := range order {
		order[i] = i
	}
	random := uint64(1)
	next := func(n int) int { // xorshift64*, so the order does not depend on Go's own
		random ^= random >> 12
		random ^= random << 25
		random ^= random >> 27
		return int((random * 2685821657736338717) >> 33 % uint64(n))
	}
	residual := make([]float32, trainBatch*nCommands)
	b1, b2 := 1.0, 1.0
	for epoch := 0; epoch < trainEpochs; epoch++ {
		for i := len(order) - 1; i > 0; i-- {
			j := next(i + 1)
			order[i], order[j] = order[j], order[i]
		}
		for start := 0; start < len(order); start += trainBatch {
			batch := order[start:min(start+trainBatch, len(order))]
			eachTrainingPart(len(batch), func(lo, hi int) {
				z := make([]float64, nCommands)
				for b := lo; b < hi; b++ {
					clear(z)
					for _, t := range rows[batch[b]] {
						for c, weight := range w[t.word*nCommands : (t.word+1)*nCommands] {
							z[c] += float64(t.x * weight)
						}
					}
					top := z[0]
					for _, s := range z {
						top = max(top, s)
					}
					sum := 0.0
					for c := range z {
						z[c] = expNeg(z[c] - top)
						sum += z[c]
					}
					out := residual[b*nCommands : (b+1)*nCommands]
					want := targets[batch[b]]
					for c := range out {
						p := z[c] / sum
						if len(want) == 0 { // nothing does it: no command is favoured
							p -= 1 / float64(nCommands)
						}
						out[c] = float32(p)
					}
					// Of commands that answer equally well, the first listed is
					// the one to show first.
					for k, c := range want {
						share := 1 / float64(len(want)+1)
						if k == 0 {
							share *= 2
						}
						out[c] -= float32(share)
					}
				}
			})
			uses := make([][]trainTerm, nWords) // word -> the batch's requests with it
			for b, e := range batch {
				for _, t := range rows[e] {
					uses[t.word] = append(uses[t.word], trainTerm{word: b, x: t.x})
				}
			}
			b1, b2 = b1*0.9, b2*0.999
			rate := float32(trainRate * (1 - float64(epoch)/trainEpochs) / (1 - b1))
			root := float32(1 / math.Sqrt(1-b2))
			size := float32(len(batch))
			eachTrainingPart(nWords, func(lo, hi int) {
				g := make([]float32, nCommands)
				for k := lo; k < hi; k++ {
					clear(g)
					for _, u := range uses[k] {
						for c, r := range residual[u.word*nCommands : (u.word+1)*nCommands] {
							g[c] += float32(u.x * r)
						}
					}
					row, rm, rv := w[k*nCommands:(k+1)*nCommands], m[k*nCommands:(k+1)*nCommands], v[k*nCommands:(k+1)*nCommands]
					for c := range row {
						d := float32(g[c]/size) + float32(trainDecay*row[c])
						rm[c] = float32(0.9*rm[c]) + float32(0.1*d)
						rv[c] = float32(0.999*rv[c]) + float32(float32(0.001*d)*d)
						row[c] -= float32(rate*rm[c]) / (float32(float32(math.Sqrt(float64(rv[c])))*root) + 1e-8)
					}
				}
			})
		}
	}
	return w
}

// packSearchIndex keeps the heaviest weights, a byte each, in search.idx's
// form.
func packSearchIndex(commands, words []string, rarity []byte, w []float32) []byte {
	size := make([]float64, len(w))
	for i, x := range w {
		size[i] = math.Abs(float64(x))
	}
	sort.Float64s(size)
	least := 0.0
	if len(size) > maxIndexWeight {
		least = size[len(size)-maxIndexWeight]
	}
	step := float32(size[len(size)-1] / 127)

	var out bytes.Buffer
	number := func(n int) { out.Write(binary.AppendUvarint(nil, uint64(n))) }
	frontCoded := func(before, s string) {
		k := 0
		for k < len(before) && k < len(s) && before[k] == s[k] {
			k++
		}
		number(k)
		number(len(s) - k)
		out.WriteString(s[k:])
	}
	out.WriteString(searchIndexMagic)
	out.WriteByte(searchIndexVersion)
	out.Write(binary.LittleEndian.AppendUint32(nil, math.Float32bits(step)))
	number(len(commands))
	before := ""
	for _, c := range commands {
		c = strings.TrimPrefix(c, "p202 ")
		frontCoded(before, c)
		before = c
	}
	number(len(words))
	before = ""
	for k, word := range words {
		frontCoded(before, word)
		before = word
		out.WriteByte(rarity[k])
		var packed []byte
		n, last := 0, 0
		for c, x := range w[k*len(commands) : (k+1)*len(commands)] {
			q := math.Round(float64(x) / float64(step))
			if q == 0 || math.Abs(float64(x)) < least {
				continue
			}
			packed = binary.AppendUvarint(packed, uint64(c-last))
			packed = append(packed, byte(int8(q)))
			n, last = n+1, c
		}
		number(n)
		out.Write(packed)
	}
	return out.Bytes()
}

// searchIndexCommands are the commands search answers with.
func searchIndexCommands() []string {
	var out []string
	tree := buildCommandTree(rootCmd)
	for i := range tree.Commands {
		if searchable(&tree.Commands[i]) {
			out = append(out, tree.Commands[i].Path)
		}
	}
	return out
}

const searchIndexUpdateLine = "go test ./cmd -run TestSearchIndexIsCurrent -update-search-index"

// search.idx is what searchdata/ and the command tree build, byte for byte.
func TestSearchIndexIsCurrent(t *testing.T) {
	built, err := buildSearchIndex(searchIndexCommands(), readSearchExamples(t))
	if err != nil {
		t.Fatal(err)
	}
	if *updateSearchIndex {
		if err := os.WriteFile("search.idx", built, 0o644); err != nil {
			t.Fatal(err)
		}
		t.Logf("wrote search.idx, %d bytes", len(built))
		return
	}
	if !bytes.Equal(built, searchIndexFile) {
		t.Fatalf("search.idx (%d bytes) is not what searchdata/ builds (%d bytes); rebuild it from go-cli/: %s", len(searchIndexFile), len(built), searchIndexUpdateLine)
	}
}
