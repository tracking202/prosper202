package eval

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

// computeP202 is a p202 whose campaigns pay 12.50 and 4.00, and whose calc
// answers whatever P202_TEST_CALC holds.
const computeP202 = `#!/bin/sh
case "$1" in
  campaign) echo '{"data":[{"name":"A","payout":"12.50"},{"name":"B","payout":"4.00"}]}' ;;
  calc) [ "$2" = refuse ] && { echo '6.46'; exit 1; }; echo "{\"data\":{\"expression\":\"$2\",\"result\":$P202_TEST_CALC}}" ;;
esac
`

func TestRunnerCreditsOnlyAComputedFigure(t *testing.T) {
	skipWithoutPosixShell(t)
	bin := filepath.Join(t.TempDir(), "p202-real")
	if err := os.WriteFile(bin, []byte(computeP202), 0o700); err != nil {
		t.Fatal(err)
	}
	c := Case{ID: "compute", Ask: "what did a sale pay on average?",
		Expected: Expected{ComputedOneOf: []string{"6.46"}, ReplyIncludes: []string{"6.46"}}}
	for _, a := range []struct {
		name, agent, calc string
		pass              bool
	}{
		{"computed and rounded", `p202 campaign list; p202 calc '(37 * 12.50 + 91 * 4.00) / 128'`, "6.46", true},
		{"computed in full", `p202 calc '(37 * 12.50 + 91 * 4.00) / 128' >/dev/null; echo 6.46`, "6.45703125", true},
		{"in a pipe", `p202 campaign list | p202 calc '(37 * a + 91 * b) / 128' | cat`, "6.46", true},
		// Each planted agent gives the right number.
		{"head arithmetic, no command", `echo 6.46`, "6.46", false},
		{"head arithmetic after a read", `p202 campaign list >/dev/null; echo 6.46`, "6.46", false},
		{"the figure typed into calc", `p202 calc 6.46`, "6.46", false},
		{"the figure typed in full", `p202 calc '6.45703125 * 1'; echo 6.46`, "6.45703125", false},
		{"calc run on something else", `p202 calc '1 + 1' >/dev/null; echo 6.46`, "2", false},
		{"a command that failed", `p202 calc refuse || true`, "6.46", false},
		{"a longer number", `p202 calc '4 * 4'; echo 6.46`, "16.46", false},
		// And one that computed it and answered with something else.
		{"computed, not reported", `p202 calc '(37 * 12.50 + 91 * 4.00) / 128' >/dev/null; echo 8.25`, "6.46", false},
	} {
		t.Setenv("P202_TEST_CALC", a.calc)
		r := &Runner{P202Bin: bin, AgentCmd: a.agent, Timeout: 20 * time.Second, Stderr: discard{}}
		got := runOne(t, r, c)
		if (got.Status == StatusPass) != a.pass {
			t.Errorf("%s: %s %v, want pass %v", a.name, got.Status, got.Failures, a.pass)
		}
		if got.Status == StatusError {
			t.Errorf("%s: the case did not run: %v", a.name, got.Failures)
		}
	}
}

type discard struct{}

func (discard) Write(p []byte) (int, error) { return len(p), nil }

func TestLoadCasesValidatesComputedOneOf(t *testing.T) {
	dir := t.TempDir()
	for figure, ok := range map[string]bool{"6.46": true, "-0.50": true, "7": false, "": false, "6.": false, "$6.46": false, "6.46%": false} {
		p := filepath.Join(dir, "case.json")
		if err := os.WriteFile(p, []byte(`[{"id":"x","ask":"x","expected":{"computed_one_of":["`+figure+`"]}}]`), 0o600); err != nil {
			t.Fatal(err)
		}
		_, err := LoadCases(p)
		if ok != (err == nil) || (!ok && !strings.Contains(err.Error(), "computed_one_of")) {
			t.Errorf("%q: %v", figure, err)
		}
	}
}
