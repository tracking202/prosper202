// Command modeleval runs the discovery cases (tests/fixtures/agent-eval/discovery)
// with real models, in help-only mode. README.md beside this file says how.
//
//	modeleval run ...       measure, write results.json and summary.md
//	modeleval verdict ...   apply the keep-or-revert rule to two results files
//	modeleval agent SOCKET  the agent process `run` gives to `p202 eval run`
package main

import (
	"context"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"time"
)

const (
	exitError       = 1
	exitNotFinished = 3

	// maxBudget refuses a slip of the finger. The owner's cap for a scheduled
	// run is the workflow's.
	maxBudget = 50.0
)

func main() {
	if len(os.Args) < 2 {
		fmt.Fprintln(os.Stderr, "usage: modeleval run|verdict|agent")
		os.Exit(2)
	}
	switch os.Args[1] {
	case "agent":
		if len(os.Args) != 3 {
			fmt.Fprintln(os.Stderr, "usage: modeleval agent SOCKET")
			os.Exit(2)
		}
		os.Exit(runAgent(os.Args[2], os.Stdin, os.Stdout, os.Stderr))
	case "run":
		os.Exit(runMain(os.Args[2:], os.Getenv, os.Stderr))
	case "verdict":
		os.Exit(verdictMain(os.Args[2:], os.Stdout, os.Stderr))
	default:
		fmt.Fprintf(os.Stderr, "unknown command %q; want run, verdict or agent\n", os.Args[1])
		os.Exit(2)
	}
}

// knownModels are the defaults and the models whose prices are here, in
// dollars per million tokens. Another model needs its prices given.
//
// Anthropic: platform.claude.com pricing, read 2026-12-23. The cache write
// price is the 5-minute one. OpenAI: developers.openai.com/api/docs/pricing,
// standard tier, short context, read 2026-12-23.
var knownModels = map[string]map[string]Prices{
	"anthropic": {
		"claude-opus-5-6":   {Input: 4, Output: 20, CacheRead: 0.20, CacheWrite: 5},
		"claude-opus-5-5":   {Input: 4, Output: 20, CacheRead: 0.20, CacheWrite: 5},
		"claude-sonnet-5-6": {Input: 2, Output: 10, CacheRead: 0.10, CacheWrite: 2.5},
		"claude-haiku-5-5":  {Input: 0.10, Output: 0.50, CacheRead: 0.01, CacheWrite: 0.125},
	},
	"openai": {
		"gpt-5.6-sol":   {Input: 5, Output: 30, CacheRead: 0.50, CacheWrite: 6.25},
		"gpt-5.6-terra": {Input: 2, Output: 12, CacheRead: 0.20, CacheWrite: 2.5},
		"gpt-5.6-luna":  {Input: 0.20, Output: 1.20, CacheRead: 0.02, CacheWrite: 0.25},
	},
}

const (
	defaultAnthropicModel = "claude-opus-5-6"
	// The models after GPT-5.6 take tool calls only through another API, and
	// GPT-5.6 takes them here only with its reasoning off.
	defaultOpenAIModel = "gpt-5.6-terra"
	openAIBaseURL      = "https://api.openai.com/v1"
	openAIEffort       = "none"
)

// configuredFamilies reads the environment: a family runs when its key is
// there. The second result says which did not and what it lacks.
func configuredFamilies(env func(string) string, limits Limits, hc *http.Client) ([]*Family, []string, error) {
	var families []*Family
	var notRun []string
	for _, f := range []struct {
		name, prefix, model string
		provider            func(key, model string) (Provider, error)
	}{
		{"anthropic", "MODEL_EVAL_ANTHROPIC_", defaultAnthropicModel, func(key, model string) (Provider, error) {
			return newAnthropic(key, env("MODEL_EVAL_ANTHROPIC_BASE_URL"), model, hc), nil
		}},
		{"openai", "MODEL_EVAL_OPENAI_", defaultOpenAIModel, func(key, model string) (Provider, error) {
			base := env("MODEL_EVAL_OPENAI_BASE_URL")
			effort := env("MODEL_EVAL_OPENAI_REASONING_EFFORT")
			if base == "" {
				base = openAIBaseURL
				if effort == "" {
					effort = openAIEffort
				}
			}
			if !strings.HasPrefix(base, "https://") && !strings.HasPrefix(base, "http://127.0.0.1:") {
				return nil, fmt.Errorf("MODEL_EVAL_OPENAI_BASE_URL %q: want an https address, since the key is sent to it", base)
			}
			return &openaiProvider{key: key, baseURL: base, model: model, effort: effort, hc: hc}, nil
		}},
	} {
		key := strings.TrimSpace(env(f.prefix + "API_KEY"))
		if key == "" {
			notRun = append(notRun, fmt.Sprintf("the %s family: the secret %sAPI_KEY is not set", f.name, f.prefix))
			continue
		}
		model := strings.TrimSpace(env(f.prefix + "MODEL"))
		if model == "" {
			model = f.model
		}
		prices, known := knownModels[f.name][model]
		if given := strings.TrimSpace(env(f.prefix + "PRICES")); given != "" {
			var err error
			if prices, err = ParsePrices(given); err != nil {
				return nil, nil, fmt.Errorf("%sPRICES: %w", f.prefix, err)
			}
		} else if !known {
			return nil, nil, fmt.Errorf("the price of %s model %q is not known, so its cost cannot be capped: set %sPRICES to \"input,output,cache read,cache write\" in dollars per million tokens",
				f.name, model, f.prefix)
		}
		provider, err := f.provider(key, model)
		if err != nil {
			return nil, nil, err
		}
		families = append(families, &Family{Name: f.name, Model: model, Prices: prices, Provider: provider, Limits: limits})
	}
	return families, notRun, nil
}

type stringList []string

func (l *stringList) String() string     { return strings.Join(*l, ",") }
func (l *stringList) Set(s string) error { *l = append(*l, s); return nil }

func runMain(args []string, env func(string) string, stderr io.Writer) int {
	log := func(format string, args ...any) { fmt.Fprintf(stderr, "modeleval: "+format+"\n", args...) }
	if err := hideMemory(); err != nil {
		log("%v", err)
		return exitError
	}
	return runWith(args, env, defaultLimits, log)
}

func runWith(args []string, env func(string) string, limits Limits, log func(string, ...any)) int {
	fs := flag.NewFlagSet("modeleval run", flag.ContinueOnError)
	bin := fs.String("p202", "", "the p202 whose help is measured (required)")
	base := fs.String("base-p202", "", "a p202 built from another commit, to compare with")
	tuning := fs.String("tuning", "", "case file or directory of the tuning split (required)")
	heldOut := fs.String("held-out", "", "case file of the held-out split, .json or .json.gz")
	tuningCases := fs.Int("tuning-cases", 0, "how many tuning cases to run; 0 for all")
	heldOutCases := fs.Int("held-out-cases", 0, "how many held-out cases to run; 0 for all")
	repeat := fs.Int("repeat", 1, "attempts a case")
	budget := fs.Float64("budget", 0, "the most the run may cost, in US dollars, all families together (required)")
	minutes := fs.Int("max-minutes", 60, "the longest the run may take")
	out := fs.String("out", "", "directory for results.json and summary.md (required)")
	previous := fs.String("previous", "", "results.json of the run to compare with")
	noPrevious := fs.String("no-previous", "There is no earlier run to compare with.", "what to say without --previous")
	commit := fs.String("commit", "", "the commit measured, for the summary")
	var docs stringList
	fs.Var(&docs, "docs", "run again with this file in the model's context (repeatable)")
	if err := fs.Parse(args); err != nil {
		return 2
	}
	usage := func(format string, args ...any) int { log(format, args...); return 2 }
	switch {
	case fs.NArg() > 0:
		return usage("unexpected argument %q", fs.Arg(0))
	case *bin == "" || *tuning == "" || *out == "":
		return usage("--p202, --tuning and --out are required")
	case !(*budget > 0 && *budget <= maxBudget):
		return usage("--budget: want dollars above 0 and up to %.0f", maxBudget)
	case *repeat < 1 || *minutes < 1 || *tuningCases < 0 || *heldOutCases < 0:
		return usage("--repeat and --max-minutes are at least 1, and the case counts at least 0")
	}

	families, notRun, err := configuredFamilies(env, limits, &http.Client{})
	if err != nil {
		log("%v", err)
		return exitError
	}
	if len(families) == 0 {
		log("nothing was measured: %s", strings.Join(notRun, "; "))
		return exitError
	}
	// One pot: the dearer family may use what the cheaper one leaves.
	pot := &Budget{cap: *budget}
	for _, f := range families {
		f.Budget = pot
	}

	plan, cleanup, err := makePlan(*bin, *base, docs, map[string]string{splitTuning: *tuning, splitHeldOut: *heldOut},
		map[string]int{splitTuning: *tuningCases, splitHeldOut: *heldOutCases})
	if err != nil {
		log("%v", err)
		return exitError
	}
	defer cleanup()
	plan.Repeat, plan.CapUSD, plan.Commit = *repeat, *budget, *commit

	var earlier *Results
	why := *noPrevious
	if *previous != "" {
		if earlier, err = readResults(*previous); err != nil {
			why = "The last run's results could not be read, so there is no comparison: " + err.Error()
			log("%s", why)
		}
	}

	ctx, cancel := context.WithTimeout(context.Background(), time.Duration(*minutes)*time.Minute)
	defer cancel()
	results := plan.run(ctx, families, notRun, log)
	if err := writeOut(*out, results, report(results, earlier, why)); err != nil {
		log("%v", err)
		return exitError
	}
	if !results.Finished {
		log("NOT FINISHED; summary.md says why")
		return exitNotFinished
	}
	log("finished")
	return 0
}

func makePlan(bin, base string, docs []string, paths map[string]string, counts map[string]int) (Plan, func(), error) {
	p := Plan{Splits: map[string][]evalCase{}}
	var err error
	if p.Self, err = os.Executable(); err != nil {
		return p, nil, fmt.Errorf("finding this program: %w", err)
	}
	// The runner is started in this directory, the agent in another.
	if p.Runner, err = filepath.Abs(bin); err != nil {
		return p, nil, fmt.Errorf("--p202: %w", err)
	}
	p.Arms = []Arm{{Name: armHelp, Bin: p.Runner}}
	if base != "" {
		if base, err = filepath.Abs(base); err != nil {
			return p, nil, fmt.Errorf("--base-p202: %w", err)
		}
		p.Arms = append(p.Arms, Arm{Name: armBase, Bin: base})
	}
	if len(docs) > 0 {
		system := "Prosper202 ships these files for AI agents."
		for _, file := range docs {
			raw, err := os.ReadFile(file)
			if err != nil {
				return p, nil, fmt.Errorf("--docs: %w", err)
			}
			system += fmt.Sprintf("\n\n<file name=%q>\n%s\n</file>", filepath.Base(file), raw)
		}
		p.Arms = append(p.Arms, Arm{Name: armDocs, Bin: p.Runner, System: system})
	}
	ids := map[string]bool{}
	for _, split := range []string{splitTuning, splitHeldOut} {
		if paths[split] == "" {
			continue
		}
		cases, err := loadCases(paths[split])
		if err != nil {
			return p, nil, err
		}
		if n := counts[split]; n > 0 && n < len(cases) {
			cases = cases[:n]
		}
		if slices.ContainsFunc(cases, func(c evalCase) bool { return ids[c.ID] }) {
			return p, nil, errors.New("a held-out case is in the tuning split too")
		}
		for _, c := range cases {
			ids[c.ID] = true
		}
		p.Splits[split] = cases
	}
	if p.TempDir, err = os.MkdirTemp("", "modeleval-"); err != nil {
		return p, nil, fmt.Errorf("making a temporary directory: %w", err)
	}
	return p, func() {
		if err := os.RemoveAll(p.TempDir); err != nil {
			fmt.Fprintln(os.Stderr, "modeleval: could not remove", p.TempDir, err)
		}
	}, nil
}

func writeOut(dir string, r *Results, summary string) error {
	raw, err := json.MarshalIndent(r, "", " ")
	if err != nil {
		return fmt.Errorf("encoding the results: %w", err)
	}
	if err := os.MkdirAll(dir, 0o755); err != nil {
		return fmt.Errorf("--out: %w", err)
	}
	if err := os.WriteFile(filepath.Join(dir, "results.json"), raw, 0o644); err != nil {
		return fmt.Errorf("writing the results: %w", err)
	}
	if err := os.WriteFile(filepath.Join(dir, "summary.md"), []byte(summary), 0o644); err != nil {
		return fmt.Errorf("writing the summary: %w", err)
	}
	return nil
}

// verdictMain compares two runs of `run`, the first without the edit.
func verdictMain(args []string, stdout, stderr io.Writer) int {
	fs := flag.NewFlagSet("modeleval verdict", flag.ContinueOnError)
	fs.SetOutput(stderr)
	before := fs.String("before", "", "results.json without the edit (required)")
	after := fs.String("after", "", "results.json with the edit (required)")
	if err := fs.Parse(args); err != nil {
		return 2
	}
	if *before == "" || *after == "" || fs.NArg() > 0 {
		fmt.Fprintln(stderr, "modeleval verdict: --before and --after are required, and nothing else")
		return 2
	}
	b, errB := readResults(*before)
	a, errA := readResults(*after)
	if err := errors.Join(errB, errA); err != nil {
		fmt.Fprintln(stderr, "modeleval verdict:", err)
		return exitError
	}
	compared := 0
	for _, f := range a.Families {
		i := slices.IndexFunc(b.Families, func(o FamilyResult) bool { return o.Family == f.Family && o.Model == f.Model })
		if i < 0 {
			fmt.Fprintf(stdout, "%s: not in the run before\n", plain(f.Model))
			continue
		}
		compared++
		v := editVerdict(a.Finished && b.Finished, b.Families[i], armHelp, f, armHelp)
		fmt.Fprintf(stdout, "%s: %s\n\n", plain(f.Model), v.Verdict)
		writeVerdict(func(format string, args ...any) { fmt.Fprintf(stdout, format+"\n", args...) }, v)
	}
	if compared == 0 {
		fmt.Fprintln(stderr, "modeleval verdict: the two runs share no model")
		return exitError
	}
	return 0
}
