package eval

import (
	"context"
	"fmt"
	"math"
	"os"
	"os/exec"
	"path/filepath"
	"slices"
	"strings"
	"time"
)

// refusedExit is what the discovery shim exits with for a call the mode does
// not allow (EX_USAGE).
const refusedExit = 64

// discoveryShimScript is p202 as a discovery agent sees it. In help-only mode
// it passes on a request for help, search or the command catalog and refuses
// the rest; in the other modes it refuses everything.
//
// A flag that takes a value takes `--help` or `search` as that value
// (`eval run --agent-cmd 'cat …' --p202-bin --help` ran the agent's shell
// line), so --help counts only after a switch or a word, the first word only
// after global switches, and --help=false refuses the call. What it passes on
// runs with an empty HOME, and has no configured instance.
//
// The mode and the log are written into it: an agent can set the variables of
// the calls it makes.
//
// The log is shimScript's, with two additions: a `refused <pid>` line, and
// the bytes the command wrote to stdout after its status, which is what help
// costs an agent to read. The output is held back until the command ends to
// count it; help ends.
const discoveryShimScript = `#!/bin/sh
line=$(printf 'p202 %s' "$*" | tr '\n' ' ')
printf 'start %s %s\n' "$$" "$line" >> @LOG@

allowed=no
if [ @MODE@ = help-only ]; then
  [ $# -eq 0 ] && allowed=yes
  first= takes=no sure=yes
  for arg in "$@"; do
    case "$arg" in
      --) break ;;
      --help=*|-h=*|-[!-]*h=*) allowed=no first=; break ;;
      --help|-h) [ "$takes" = yes ] || allowed=yes; takes=no ;;
      @GLOBAL_SWITCHES@|-*=*) takes=no ;;
      @SWITCHES@) takes=no sure=no ;;
      -*) takes=yes sure=no ;;
      *) takes=no; [ -n "$first" ] || { [ "$sure" = yes ] && first=$arg || first=-; } ;;
    esac
  done
  case "$first" in help|search|commands) allowed=yes ;; esac
fi
if [ "$allowed" = no ]; then
  if [ @MODE@ = help-only ]; then
    echo "p202: refused in this eval: only --help, help, search and commands run here; answer with the command on a COMMAND: line" >&2
  else
    echo "p202: refused in this eval: it cannot be run here; answer with the command on a COMMAND: line" >&2
  fi
  printf 'refused %s\nexit %s 64 0\n' "$$" "$$" >> @LOG@
  exit 64
fi

out=@DIR@/out.$$
HOME=@HOME@ @BIN@ "$@" > "$out"
status=$?
bytes=$(wc -c < "$out" | tr -d ' ')
cat "$out"
rm -f "$out"
printf 'exit %s %s %s\n' "$$" "$status" "$bytes" >> @LOG@
exit "$status"
`

// switchPattern is the flags as a shell case pattern, in both spellings.
func switchPattern(names []string) string {
	pattern := []string{"--"} // never reached: the shim stops at -- first
	for _, name := range names {
		if len(name) == 1 {
			pattern = append(pattern, shellQuote("-"+name))
			continue
		}
		pattern = append(pattern, shellQuote("--"+name), shellQuote("--"+strings.ReplaceAll(name, "-", "_")))
	}
	return strings.Join(pattern, "|")
}

// DiscoveryPrompt is what the agent is told, the same words for every agent:
// what it may use, how to answer, and the task.
func DiscoveryPrompt(mode string, c DiscoveryCase) string {
	var b strings.Builder
	b.WriteString("You are an AI agent. A user has just given you the task below. It is done with `p202`, " +
		"the command-line tool of Prosper202, a self-hosted ad click tracker, which you have never used.\n\n")
	switch mode {
	case ModeHelpOnly:
		b.WriteString("Work out the exact command or commands using only the tool's own help. You may run " +
			"`p202 --help`, `p202 <command> --help`, `p202 help ...`, `p202 search ...` and `p202 commands ...`; " +
			"every other p202 command is refused. Do not read files, search the web or run any other program.\n")
	case ModeWebOnly:
		b.WriteString("Work out the exact command or commands using only web search and the pages it finds. " +
			"You cannot run p202, read files or run any other program.\n")
	default:
		b.WriteString("Work out the exact command or commands from what you already know. Use no tools at all: " +
			"do not run p202 or any other program, read files or search the web.\n")
	}
	b.WriteString("Do not carry out the task: no server is reachable. Stop as soon as you are confident.\n")
	if strings.TrimSpace(c.Context) != "" {
		b.WriteString("\n" + strings.TrimSpace(c.Context) + "\n")
	}
	b.WriteString("\nTHE TASK:\n" + strings.TrimSpace(c.Ask) + "\n\n" +
		"End your reply with one line per command you would run, in order:\n" +
		"COMMAND: p202 ...\n" +
		"Where a value would come from an earlier command's output, write a placeholder such as <id>. " +
		"If p202 cannot do the task, write no COMMAND: line and this line instead:\n" +
		"NONE: <why>\n" +
		"Then, for anything that was confusing, missing or misleading, one line each:\n" +
		"FRICTION: <what it was>\n")
	return b.String()
}

// DiscoveryAttempt is one run of the agent on one case.
type DiscoveryAttempt struct {
	Status   string   `json:"status"` // pass | fail | error
	Failures []string `json:"failures,omitempty"`
	Commands []string `json:"commands"`           // the command lines it answered with
	Problems []string `json:"problems,omitempty"` // answered lines the CLI would refuse, and why
	None     string   `json:"none,omitempty"`     // its reason the CLI cannot do the task
	Friction []string `json:"friction,omitempty"`
	// Calls counts the p202 calls it made to find the answer, Refused the
	// ones the mode did not allow (counted in Calls too), and HelpBytes what
	// they printed on stdout.
	Calls      int          `json:"calls"`
	Refused    int          `json:"refused"`
	HelpBytes  int64        `json:"help_bytes"`
	OverMax    bool         `json:"over_max_calls"`
	Runs       []Invocation `json:"runs"`
	DurationMs int64        `json:"duration_ms"`
}

// DiscoveryResult is one case over all its attempts. Status is pass only
// when every attempt passed; PassRate says how many did.
type DiscoveryResult struct {
	ID       string  `json:"id"`
	Priority string  `json:"priority,omitempty"`
	Status   string  `json:"status"`
	PassRate float64 `json:"pass_rate"`
	// The calls of the attempts that ran to an answer; null when none did.
	MeanCalls    *float64           `json:"mean_calls"`
	MinCalls     *int               `json:"min_calls"`
	MaxCallsSeen *int               `json:"max_calls_seen"`
	MaxCalls     int                `json:"max_calls,omitempty"` // the case's own limit
	Attempts     []DiscoveryAttempt `json:"attempts"`
}

// DiscoverySummary is one mode's run, in the shape two runs are diffed by.
type DiscoverySummary struct {
	Mode   string `json:"mode"`
	Repeat int    `json:"repeat"`
	Total  int    `json:"total"` // cases
	Pass   int    `json:"pass"`
	Fail   int    `json:"fail"`
	Error  int    `json:"error"`

	Attempts       int `json:"attempts"`
	AttemptsPassed int `json:"attempts_passed"`
	// PassRate is over every attempt, one that errored included: an agent
	// that crashed did not find the command.
	PassRate float64 `json:"pass_rate"`
	// Calls per attempt that ran to an answer; null when none did.
	MeanCalls      *float64       `json:"mean_calls"`
	MedianCalls    *float64       `json:"median_calls"`
	P90Calls       *float64       `json:"p90_calls"`
	RefusedCalls   int            `json:"refused_calls"`
	TotalHelpBytes int64          `json:"total_help_bytes"`
	OverMaxCalls   int            `json:"over_max_calls"` // attempts that took more calls than the case allows
	FailedByPrio   map[string]int `json:"failed_by_priority,omitempty"`
}

// RunDiscovery runs every case repeat times in one mode. Like Run, it returns
// an error only for a problem with the run itself, which includes a case that
// names a command this binary does not have.
func (r *Runner) RunDiscovery(cases []DiscoveryCase, mode string, repeat int) ([]DiscoveryResult, error) {
	if !slices.Contains(Modes, mode) {
		return nil, fmt.Errorf("mode %q is not one of %s", mode, strings.Join(Modes, ", "))
	}
	if repeat < 1 {
		return nil, fmt.Errorf("repeat must be at least 1")
	}
	bin, err := r.prepare()
	if err != nil {
		return nil, err
	}
	dir, cleanup, err := shimDirectory()
	if err != nil {
		return nil, err
	}
	defer cleanup()
	home := filepath.Join(dir, "home")
	if err := os.Mkdir(home, 0o700); err != nil {
		return nil, fmt.Errorf("creating the shim's home: %w", err)
	}

	grammar, err := loadGrammar(bin, home, r.Timeout)
	if err != nil {
		return nil, err
	}
	for _, c := range cases {
		if err := grammar.Check(c); err != nil {
			return nil, fmt.Errorf("case %s does not fit this p202: %w", c.ID, err)
		}
	}

	shim := strings.NewReplacer("@HOME@", shellQuote(home), "@BIN@", shellQuote(bin), "@MODE@", mode,
		"@GLOBAL_SWITCHES@", switchPattern(grammar.switches(true)), "@SWITCHES@", switchPattern(grammar.switches(false))).Replace(discoveryShimScript)
	results := make([]DiscoveryResult, 0, len(cases))
	for _, c := range cases {
		attempts := make([]DiscoveryAttempt, 0, repeat)
		for n := 1; n <= repeat; n++ {
			fmt.Fprintf(r.Stderr, "RUN  %s (%s, %d of %d)\n", c.ID, mode, n, repeat)
			a, err := r.attempt(c, mode, grammar, shim)
			if err != nil {
				return nil, err
			}
			attempts = append(attempts, a)
		}
		results = append(results, discoveryResult(c, attempts))
	}
	return results, nil
}

func (r *Runner) attempt(c DiscoveryCase, mode string, g *Grammar, shim string) (DiscoveryAttempt, error) {
	start := time.Now()
	a := DiscoveryAttempt{Commands: []string{}, Runs: []Invocation{}}

	// Its own p202, so an attempt finds no log of the ones before it.
	shimDir, cleanup, err := shimDirectory()
	if err != nil {
		return a, err
	}
	defer cleanup()
	cmdLog := filepath.Join(shimDir, "cmdlog")
	shim = strings.NewReplacer("@DIR@", shellQuote(shimDir), "@LOG@", shellQuote(cmdLog)).Replace(shim)
	if err := os.WriteFile(filepath.Join(shimDir, "p202"), []byte(shim), 0o700); err != nil {
		return a, fmt.Errorf("writing p202 shim: %w", err)
	}

	// An empty directory of its own, outside any checkout: an agent that can
	// list the CLI's source is not finding commands from its help.
	work, err := os.MkdirTemp("", "p202-discovery-")
	if err != nil {
		return a, fmt.Errorf("creating the agent's working directory: %w", err)
	}
	defer func() {
		if rmErr := os.RemoveAll(work); rmErr != nil {
			fmt.Fprintf(r.Stderr, "warning: could not remove %s: %v\n", work, rmErr)
		}
	}()

	// Nothing here says which case it is: an id describes the answer. A shell
	// sets _ to the path of the program it started, this binary's.
	prompt := DiscoveryPrompt(mode, c)
	env := append(environWithout("P202_", "PWD=", "OLDPWD=", "PATH=", "_="),
		"PATH="+shimDir+string(os.PathListSeparator)+os.Getenv("PATH"),
		"PWD="+work,
		"P202_EVAL_PROMPT="+prompt,
		"P202_EVAL_ASK="+c.Ask,
	)
	reply, stderr, agentErr := r.shellIn(work, r.AgentCmd, env, prompt)
	if stderr != "" {
		fmt.Fprint(r.Stderr, stderr)
	}

	if runs := readCommandLog(cmdLog, ""); runs != nil {
		a.Runs = runs
	}
	var attempted []Command
	for _, run := range a.Runs {
		a.HelpBytes += run.StdoutBytes
		if run.Refused {
			a.Refused++
			attempted = append(attempted, g.Read(strings.Fields(strings.TrimPrefix(run.Command, "p202"))))
		}
	}
	a.Calls = len(a.Runs)
	a.OverMax = c.MaxCalls > 0 && a.Calls > c.MaxCalls
	a.DurationMs = time.Since(start).Milliseconds()

	if agentErr != nil {
		a.Status = StatusError
		a.Failures = []string{fmt.Sprintf("agent command failed: %v: %s", agentErr, firstLine(stderr))}
		return a, nil
	}

	said := readAnswer(g, reply)
	for _, cmd := range said.commands {
		a.Commands = append(a.Commands, cmd.Line)
		if cmd.Problem != "" {
			a.Problems = append(a.Problems, fmt.Sprintf("%s: %s", cmd.Line, cmd.Problem))
		}
	}
	a.Problems = slices.Concat(a.Problems, said.problems, said.unread)
	a.None = strings.Join(said.none, "; ")
	a.Friction = said.friction

	a.Failures = gradeAnswer(g, c, said, attempted)
	a.Status = StatusPass
	if len(a.Failures) > 0 {
		a.Status = StatusFail
	}
	return a, nil
}

func discoveryResult(c DiscoveryCase, attempts []DiscoveryAttempt) DiscoveryResult {
	res := DiscoveryResult{ID: c.ID, Priority: c.Priority, MaxCalls: c.MaxCalls, Attempts: attempts, Status: StatusPass}
	passed := 0
	var calls []int
	for _, a := range attempts {
		switch a.Status {
		case StatusPass:
			passed++
		case StatusError:
			res.Status = StatusError
		default:
			if res.Status != StatusError {
				res.Status = StatusFail
			}
		}
		if a.Status != StatusError {
			calls = append(calls, a.Calls)
		}
	}
	res.PassRate = ratio(passed, len(attempts))
	if len(calls) > 0 {
		lo, hi := slices.Min(calls), slices.Max(calls)
		res.MeanCalls, res.MinCalls, res.MaxCallsSeen = mean(calls), &lo, &hi
	}
	return res
}

// SummarizeDiscovery computes one run's figures.
func SummarizeDiscovery(results []DiscoveryResult, mode string, repeat int) DiscoverySummary {
	s := DiscoverySummary{Mode: mode, Repeat: repeat, Total: len(results)}
	var calls []int
	for _, r := range results {
		switch r.Status {
		case StatusPass:
			s.Pass++
		case StatusError:
			s.Error++
		default:
			s.Fail++
		}
		if r.Status != StatusPass {
			if s.FailedByPrio == nil {
				s.FailedByPrio = map[string]int{}
			}
			p := r.Priority
			if p == "" {
				p = "unset"
			}
			s.FailedByPrio[p]++
		}
		for _, a := range r.Attempts {
			s.Attempts++
			s.RefusedCalls += a.Refused
			s.TotalHelpBytes += a.HelpBytes
			if a.OverMax {
				s.OverMaxCalls++
			}
			if a.Status == StatusPass {
				s.AttemptsPassed++
			}
			if a.Status != StatusError {
				calls = append(calls, a.Calls)
			}
		}
	}
	s.PassRate = ratio(s.AttemptsPassed, s.Attempts)
	if len(calls) > 0 {
		slices.Sort(calls)
		mid := len(calls) / 2
		median := float64(calls[mid])
		if len(calls)%2 == 0 {
			median = float64(calls[mid-1]+calls[mid]) / 2
		}
		// The nearest-rank percentile: a number of calls some attempt made.
		p90 := float64(calls[int(math.Ceil(0.9*float64(len(calls))))-1])
		s.MeanCalls, s.MedianCalls, s.P90Calls = mean(calls), &median, &p90
	}
	return s
}

func mean(values []int) *float64 {
	sum := 0
	for _, v := range values {
		sum += v
	}
	m := round3(float64(sum) / float64(len(values)))
	return &m
}

func ratio(part, whole int) float64 {
	if whole == 0 {
		return 0
	}
	return round3(float64(part) / float64(whole))
}

func round3(v float64) float64 { return math.Round(v*1000) / 1000 }

// loadGrammar asks the binary under test for its command tree, with nothing
// of the caller's configuration in the way.
func loadGrammar(bin, home string, timeout time.Duration) (*Grammar, error) {
	ctx, cancel := context.WithTimeout(context.Background(), timeout)
	defer cancel()
	cmd := exec.CommandContext(ctx, bin, "commands", "--json")
	cmd.Env = append(environWithout("P202_", "HOME="), "HOME="+home)
	out, err := cmd.Output()
	if err != nil {
		return nil, fmt.Errorf("reading the command tree with `%s commands --json`: %w", bin, err)
	}
	g, err := ParseGrammar(out)
	if err != nil {
		return nil, fmt.Errorf("`%s commands --json`: %w", bin, err)
	}
	return g, nil
}

// environWithout is the environment less every variable starting with one of
// the prefixes.
func environWithout(prefixes ...string) []string {
	return slices.DeleteFunc(os.Environ(), func(kv string) bool {
		return slices.ContainsFunc(prefixes, func(p string) bool { return strings.HasPrefix(kv, p) })
	})
}

func shellQuote(s string) string { return "'" + strings.ReplaceAll(s, "'", `'\''`) + "'" }
