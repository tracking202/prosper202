package cmd

import (
	"bytes"
	"compress/gzip"
	"crypto/sha256"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"regexp/syntax"
	"runtime"
	"strings"
	"testing"

	"p202/internal/eval"
)

// realCLI is this package's CLI as a program of its own: the test binary,
// which main_test.go runs as p202 when mcpTestChildEnv is set.
func realCLI(t *testing.T) string {
	t.Helper()
	if runtime.GOOS == "windows" {
		t.Skip("eval runner needs a POSIX shell")
	}
	self, err := os.Executable()
	if err != nil {
		t.Fatal(err)
	}
	bin := filepath.Join(t.TempDir(), "p202-under-test")
	script := "#!/bin/sh\n" + mcpTestChildEnv + "=1 exec '" + self + "' \"$@\"\n"
	if err := os.WriteFile(bin, []byte(script), 0o700); err != nil {
		t.Fatal(err)
	}
	return bin
}

type discoveryOutput struct {
	Data    []eval.DiscoveryResult `json:"data"`
	Summary map[string]interface{} `json:"summary"`
}

func runDiscoveryEval(t *testing.T, args ...string) (discoveryOutput, error) {
	t.Helper()
	stdout, _, err := executeCommand(append([]string{"eval", "run", "--json"}, args...)...)
	var out discoveryOutput
	if jsonErr := json.Unmarshal([]byte(stdout), &out); jsonErr != nil {
		t.Fatalf("stdout is not JSON: %v (command error: %v)\n%s", jsonErr, err, stdout)
	}
	return out, err
}

// discoveryDir holds the shipped discovery cases.
func discoveryDir() string {
	return repoPath("tests", "fixtures", "agent-eval", "discovery")
}

// The whole path a person runs: the real CLI behind the shim, an agent that
// reads help and answers, the figures on stdout, exit 5 for the case it
// cannot solve.
func TestEvalRunHelpOnlyAgainstTheRealCLI(t *testing.T) {
	bin := realCLI(t)
	setTestHome(t, t.TempDir())
	file := filepath.Join(t.TempDir(), "cases.json")
	if err := os.WriteFile(file, []byte(`[
 {"id":"solvable","priority":"high","ask":"What did we make yesterday?","max_calls":3,
  "steps":[{"one_of":[{"cmd":"report summary","flags":{"period":"yesterday"}}]}]},
 {"id":"unsolvable","priority":"critical","ask":"Which countries lost money?",
  "steps":[{"one_of":[{"cmd":"report breakdown","flags":{"breakdown":"country"}}]}]}]`), 0o600); err != nil {
		t.Fatal(err)
	}
	agent := `p202 report summary --help | grep -q -- --period || { echo "help did not reach the agent" >&2; exit 1; }
p202 search profit yesterday >/dev/null || exit 1
p202 campaign list 2>refusal; [ $? -eq 64 ] && [ "$(wc -l < refusal)" -eq 1 ] || { echo "campaign list was not refused with 64 in one line" >&2; exit 1; }
echo 'COMMAND: p202 report summary --period yesterday'`

	out, err := runDiscoveryEval(t, "--mode", "help-only", "--cases", file, "--agent-cmd", agent, "--p202-bin", bin, "--repeat", "2")
	if err == nil || exitCodeForError(err) != ExitPartialFailure {
		t.Fatalf("the unsolvable case: %v, want exit %d", err, ExitPartialFailure)
	}
	if hint := hintFor(err); !strings.Contains(hint, "--only") {
		t.Errorf("hint %q does not say how to rerun one case", hint)
	}
	if len(out.Data) != 2 || out.Data[0].Status != "pass" || out.Data[1].Status != "fail" {
		t.Fatalf("results %+v, want solvable pass and unsolvable fail", out.Data)
	}
	a := out.Data[0].Attempts[0]
	if len(out.Data[0].Attempts) != 2 || a.Calls != 3 || a.Refused != 1 || a.HelpBytes < 1000 {
		t.Errorf("attempt %+v, want 3 calls, 1 refused, and the help's bytes", a)
	}
	for key, want := range map[string]interface{}{
		"mode": "help-only", "repeat": 2.0, "total": 2.0, "pass": 1.0, "fail": 1.0, "attempts": 4.0,
		"pass_rate": 0.5, "mean_calls": 3.0, "median_calls": 3.0, "p90_calls": 3.0, "refused_calls": 4.0,
		"total_help_bytes": float64(4 * a.HelpBytes),
	} {
		if out.Summary[key] != want {
			t.Errorf("summary.%s = %v, want %v", key, out.Summary[key], want)
		}
	}
}

// Without p202 in the mode, an agent still answers, and no call gets through.
func TestEvalRunWebAndMemoryModesRefuseP202(t *testing.T) {
	bin := realCLI(t)
	setTestHome(t, t.TempDir())
	for _, mode := range []string{"web-only", "memory-only"} {
		out, err := runDiscoveryEval(t, "--mode", mode, "--cases", discoveryDir(), "--only", "discovery-001-yesterday-in-one-figure",
			"--agent-cmd", `p202 --help; [ $? -eq 64 ] || exit 1; echo 'COMMAND: p202 report summary --period yesterday'`, "--p202-bin", bin, "--repeat", "1")
		if err != nil {
			t.Fatalf("%s: %v", mode, err)
		}
		if out.Summary["pass"] != 1.0 || out.Summary["refused_calls"] != 1.0 || out.Summary["total_help_bytes"] != 0.0 {
			t.Errorf("%s: summary %v", mode, out.Summary)
		}
	}
}

func TestEvalRunDiscoveryErrorContract(t *testing.T) {
	bin := realCLI(t)
	setTestHome(t, t.TempDir())
	behavioral := filepath.Join(t.TempDir(), "behavioral.json")
	if err := os.WriteFile(behavioral, []byte(`[{"id":"a","ask":"x","expected":{"rubric":"PASS"}}]`), 0o600); err != nil {
		t.Fatal(err)
	}
	for name, tc := range map[string]struct {
		args       []string
		says, hint string
	}{
		"an unknown mode":           {[]string{"--mode", "offline", "--cases", discoveryDir()}, "help-only, web-only, memory-only", ""},
		"--repeat without --mode":   {[]string{"--repeat", "2", "--cases", behavioral}, "--mode", "--mode help-only"},
		"--repeat 0":                {[]string{"--mode", "help-only", "--repeat", "0", "--cases", discoveryDir()}, "--repeat must be at least 1", ""},
		"--judge-cmd with --mode":   {[]string{"--mode", "help-only", "--judge-cmd", "echo PASS", "--cases", discoveryDir()}, "--judge-cmd", "Drop --judge-cmd"},
		"behavioral cases":          {[]string{"--mode", "help-only", "--cases", behavioral}, `unknown field "expected"`, "without --mode"},
		"an --only no case answers": {[]string{"--mode", "help-only", "--cases", discoveryDir(), "--only", "nope"}, "nope", ""},
	} {
		stdout, _, err := executeCommand(append([]string{"eval", "run", "--json", "--agent-cmd", "echo", "--p202-bin", bin}, tc.args...)...)
		if err == nil || exitCodeForError(err) != ExitValidation || !strings.Contains(err.Error(), tc.says) {
			t.Errorf("%s: %v (exit %d), want a validation error saying %q", name, err, exitCodeForError(err), tc.says)
			continue
		}
		if !strings.Contains(hintFor(err), tc.hint) || stdout != "" {
			t.Errorf("%s: hint %q, stdout %q", name, hintFor(err), stdout)
		}
	}
}

// Every shipped discovery case fits this CLI, and every alternative of its
// steps can be passed: the answer the alternative spells out passes. One that
// fails here would fail every agent.
func TestShippedDiscoveryCasesCanBeSolved(t *testing.T) {
	bin := realCLI(t)
	setTestHome(t, t.TempDir())
	cases, err := eval.LoadDiscoveryCases(discoveryDir())
	if err != nil {
		t.Fatal(err)
	}
	if len(cases) < 70 {
		t.Fatalf("%d discovery cases: the loader no longer reads the directory", len(cases))
	}
	for _, c := range cases {
		if c.MaxCalls == 0 || c.Priority == "" {
			t.Errorf("%s: a shipped case says its priority and max_calls", c.ID)
		}
	}
	replies := answersTo(t, cases)
	for i, r := range gradeReplies(t, bin, replies) {
		if r.Status != "pass" {
			t.Errorf("%s: %q does not pass it: %v", replies[i].c.ID, replies[i].text, r.Attempts[0].Failures)
		}
	}
}

// caseReply is a reply to grade against a case.
type caseReply struct {
	c    eval.DiscoveryCase
	text string
}

// gradeReplies grades every reply in one run. Each gets its own copy of the
// case, whose ask is the reply's number: all the agent knows to answer by.
func gradeReplies(t *testing.T, bin string, replies []caseReply) []eval.DiscoveryResult {
	t.Helper()
	dir := t.TempDir()
	var copies []eval.DiscoveryCase
	for i, r := range replies {
		n := fmt.Sprint(i)
		c := r.c
		c.ID, c.Ask = "reply-"+n, n
		copies = append(copies, c)
		if err := os.WriteFile(filepath.Join(dir, n), []byte(r.text), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	raw, err := json.Marshal(copies)
	if err != nil {
		t.Fatal(err)
	}
	file := filepath.Join(t.TempDir(), "replies.json")
	if err := os.WriteFile(file, raw, 0o600); err != nil {
		t.Fatal(err)
	}
	out, _ := runDiscoveryEval(t, "--mode", "help-only", "--cases", file, "--repeat", "1", "--p202-bin", bin,
		"--agent-cmd", `cat '`+dir+`'/"$P202_EVAL_ASK"`)
	if len(out.Data) != len(replies) {
		t.Fatalf("%d results for %d replies", len(out.Data), len(replies))
	}
	return out.Data
}

// The eval asks' discovery cases carry the asks of cases/, word for word: an
// ask reworded there and not here would measure two different tasks.
func TestEvalAskDiscoveryCasesAreTheEvalAsks(t *testing.T) {
	behavioral, err := eval.LoadCases(repoPath("tests", "fixtures", "agent-eval", "cases"))
	if err != nil {
		t.Fatal(err)
	}
	asks := map[string]string{}
	for _, c := range behavioral {
		asks["eval-"+c.ID] = c.Ask
	}
	copies, err := eval.LoadDiscoveryCases(filepath.Join(discoveryDir(), "eval-asks.json"))
	if err != nil {
		t.Fatal(err)
	}
	if len(copies) != 40 {
		t.Errorf("%d eval asks as discovery cases, want the 40 the first pilot counted", len(copies))
	}
	for _, c := range copies {
		if want, known := asks[c.ID]; !known || c.Ask != want {
			t.Errorf("%s: its ask is not the one in cases/ (%q)", c.ID, want)
		}
	}
}

// A reserve set is the one whose hash is recorded, still fits this CLI, and is
// not read with the development cases. Its failures name no task: a message
// that quoted one would show it to whoever reads the log.
func TestReserveDiscoverySetsAreAsRecorded(t *testing.T) {
	bin := realCLI(t)
	setTestHome(t, t.TempDir())
	dir := repoPath("tests", "fixtures", "agent-eval", "discovery", "reserve")
	hashes, err := os.ReadFile(filepath.Join(dir, "HASHES"))
	if err != nil {
		t.Fatal(err)
	}
	recorded := map[string]string{}
	for _, line := range strings.Split(strings.TrimSpace(string(hashes)), "\n") {
		if sum, name, ok := strings.Cut(line, "  "); ok {
			recorded[name] = sum
		}
	}
	files, err := filepath.Glob(filepath.Join(dir, "*.json.gz"))
	if err != nil {
		t.Fatal(err)
	}
	if len(files) == 0 || len(files) != len(recorded) {
		t.Fatalf("%d reserve sets and %d recorded hashes", len(files), len(recorded))
	}
	development, err := eval.LoadDiscoveryCases(discoveryDir())
	if err != nil {
		t.Fatal(err)
	}
	inDevelopment := map[string]bool{}
	for _, c := range development {
		inDevelopment[c.Ask], inDevelopment[c.ID] = true, true
	}
	for _, file := range files {
		name := strings.TrimSuffix(filepath.Base(file), ".gz")
		packed, err := os.Open(file)
		if err != nil {
			t.Fatal(err)
		}
		unpacked, err := gzip.NewReader(packed)
		if err != nil {
			t.Fatal(err)
		}
		raw, err := io.ReadAll(unpacked)
		if err := errors.Join(err, packed.Close()); err != nil {
			t.Fatal(err)
		}
		if got := fmt.Sprintf("%x", sha256.Sum256(raw)); got != recorded[name] {
			t.Errorf("%s is not the set that was recorded: its hash is %s, %s was recorded", name, got, recorded[name])
			continue
		}

		plain := filepath.Join(t.TempDir(), name)
		if err := os.WriteFile(plain, raw, 0o600); err != nil {
			t.Fatal(err)
		}
		const stale = "%s no longer fits this p202: a command or flag it names is gone. " +
			"Move it to the development cases, corrected, and write a new set in its place"
		cases, err := eval.LoadDiscoveryCases(plain)
		if err != nil || len(cases) < 20 {
			t.Errorf(stale+" (%d tasks read, 20 needed)", name, len(cases))
			continue
		}
		if stdout, _, err := executeCommand("eval", "run", "--json", "--mode", "help-only", "--cases", plain, "--repeat", "1",
			"--p202-bin", bin, "--agent-cmd", "echo 'NONE: only asking whether the set loads'"); exitCodeForError(err) == ExitValidation || stdout == "" {
			t.Errorf(stale, name)
			continue
		}
		for _, c := range cases {
			if inDevelopment[c.Ask] || inDevelopment[c.ID] {
				t.Errorf("%s has a task the development cases have too", name)
			}
		}
		failed := 0
		for _, r := range gradeReplies(t, bin, answersTo(t, cases)) {
			if r.Status != "pass" {
				failed++
			}
		}
		if failed > 0 {
			t.Errorf("%s: %d of the answers its own steps spell out do not pass", name, failed)
		}
	}
}

// The command the reserve sets' README gives prints the figures and names no
// task. It is run on a development set packed in the reserve one's place.
func TestReserveReadmeCommandNamesNoTask(t *testing.T) {
	bin := realCLI(t)
	if _, err := exec.LookPath("jq"); err != nil {
		if os.Getenv("CI") != "" {
			t.Fatal("the documented command needs jq, and CI has to run it")
		}
		t.Skip("the documented command needs jq")
	}
	readme, err := os.ReadFile(repoPath("tests", "fixtures", "agent-eval", "discovery", "reserve", "README.md"))
	if err != nil {
		t.Fatal(err)
	}
	_, block, _ := strings.Cut(string(readme), "```bash\n")
	block, _, closed := strings.Cut(block, "```")
	const agent = `'/path/to/your-agent "$P202_EVAL_PROMPT"'`
	if !closed || strings.Count(block, agent) != 1 {
		t.Fatalf("the README's command is not the one this test runs:\n%s", block)
	}
	// --p202-bin, because the program behind go-cli/p202 here is the test binary.
	block = strings.Replace(block, agent, "'echo COMMAND: p202 report summary' --p202-bin '"+bin+"'", 1)

	set := filepath.Join(discoveryDir(), "search-queries.json")
	raw, err := os.ReadFile(set)
	if err != nil {
		t.Fatal(err)
	}
	checkout := t.TempDir()
	reserve := filepath.Join(checkout, "tests", "fixtures", "agent-eval", "discovery", "reserve")
	for _, dir := range []string{reserve, filepath.Join(checkout, "go-cli")} {
		if err := os.MkdirAll(dir, 0o700); err != nil {
			t.Fatal(err)
		}
	}
	var packed bytes.Buffer
	zip := gzip.NewWriter(&packed)
	if _, err := zip.Write(raw); err != nil {
		t.Fatal(err)
	}
	if err := zip.Close(); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(reserve, "reserve-1.json.gz"), packed.Bytes(), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(bin, filepath.Join(checkout, "go-cli", "p202")); err != nil {
		t.Fatal(err)
	}

	cmd := exec.Command("sh", "-c", block)
	cmd.Dir = checkout
	cmd.Env = append(os.Environ(), "HOME="+t.TempDir())
	said, err := cmd.CombinedOutput()
	if err != nil {
		t.Fatalf("%v\n%s", err, said)
	}
	cases, err := eval.LoadDiscoveryCases(set)
	if err != nil {
		t.Fatal(err)
	}
	var summary map[string]interface{}
	if err := json.Unmarshal(said, &summary); err != nil || summary["total"] != float64(len(cases)) {
		t.Errorf("it does not print the summary of %d tasks (%v):\n%s", len(cases), err, said)
	}
	for _, c := range cases {
		if strings.Contains(string(said), c.ID) {
			t.Errorf("it names the task %s", c.ID)
		}
	}
}

// answersTo are the replies the cases' own steps spell out: for each case one
// with every step's first alternative, one with every second, and so on.
func answersTo(t *testing.T, cases []eval.DiscoveryCase) []caseReply {
	t.Helper()
	var replies []caseReply
	for _, c := range cases {
		if c.None {
			replies = append(replies, caseReply{c, "NONE: p202 does not do this\n"})
			continue
		}
		most := 1
		for _, s := range c.Steps {
			most = max(most, len(s.OneOf))
		}
		for n := range most {
			var b strings.Builder
			for _, s := range c.Steps {
				list := s.AllOf
				if len(s.OneOf) > 0 {
					a := s.OneOf[min(n, len(s.OneOf)-1)]
					list = append([]eval.Alternative{a}, a.Then...)
				}
				for _, a := range list {
					b.WriteString("COMMAND: p202 " + argumentIn.ReplaceAllStringFunc(a.Cmd, func(quoted string) string {
						return sampleOf(t, strings.Trim(quoted, "'")) // nothing, for one that may be left out
					}))
					for name, v := range a.Flags {
						value := "true" // a switch on, or some value for any other flag
						if v != nil {
							value = sampleOf(t, *v)
						}
						b.WriteString(" --" + name + "='" + strings.ReplaceAll(value, "'", `'\''`) + "'")
					}
					b.WriteString("\n")
				}
			}
			replies = append(replies, caseReply{c, b.String()})
		}
	}
	return replies
}

var (
	expressionIn = regexp.MustCompile(`"/(?:[^"\\]|\\.)*/"`)
	argumentIn   = regexp.MustCompile(`'/[^']+/'`)
)

// sampleOf is a value a case's pattern matches: the pattern itself, with what
// stands for a regular expression (/…/) replaced by a text it matches.
func sampleOf(t *testing.T, pattern string) string {
	t.Helper()
	if strings.HasPrefix(pattern, "/") && strings.HasSuffix(pattern, "/") {
		re, err := syntax.Parse(pattern[1:len(pattern)-1], syntax.Perl)
		if err != nil {
			t.Fatal(err)
		}
		return shortestMatch(re)
	}
	if !json.Valid([]byte(pattern)) {
		return pattern
	}
	return expressionIn.ReplaceAllStringFunc(pattern, func(quoted string) string {
		var inner string
		if err := json.Unmarshal([]byte(quoted), &inner); err != nil {
			t.Fatal(err)
		}
		out, err := json.Marshal(sampleOf(t, inner))
		if err != nil {
			t.Fatal(err)
		}
		return string(out)
	})
}

func shortestMatch(re *syntax.Regexp) string {
	switch re.Op {
	case syntax.OpLiteral:
		return string(re.Rune)
	case syntax.OpCharClass:
		if regexp.MustCompile("^" + re.String() + "$").MatchString("1") {
			return "1"
		}
		return string(re.Rune[0])
	case syntax.OpAnyChar, syntax.OpAnyCharNotNL:
		return "x"
	case syntax.OpConcat:
		var b strings.Builder
		for _, sub := range re.Sub {
			b.WriteString(shortestMatch(sub))
		}
		return b.String()
	case syntax.OpAlternate, syntax.OpCapture, syntax.OpPlus:
		return shortestMatch(re.Sub[0])
	case syntax.OpRepeat:
		return strings.Repeat(shortestMatch(re.Sub[0]), re.Min)
	}
	return "" // ?, * and the empty match
}
