package cmd

import (
	"compress/gzip"
	"crypto/sha256"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path/filepath"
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

// Every shipped discovery case fits this CLI and can be passed: the answer
// its own first alternatives spell out passes, and a reply with no answer
// does not. A case that fails here would fail every agent.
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
	answers := writeAnswers(t, cases)
	out, err := runDiscoveryEval(t, "--mode", "help-only", "--cases", discoveryDir(), "--repeat", "1", "--p202-bin", bin,
		"--agent-cmd", `cat '`+answers+`'/"$(printf %s "$P202_EVAL_ASK" | cksum | tr -d ' ')"`)
	if err != nil {
		t.Errorf("a case's own answer does not pass it: %v", err)
	}
	for _, r := range out.Data {
		if r.Status != "pass" {
			t.Errorf("%s: %v", r.ID, r.Attempts[0].Failures)
		}
	}
	if out.Summary["total"] != float64(len(cases)) {
		t.Errorf("ran %v of %d cases", out.Summary["total"], len(cases))
	}
}

// writeAnswers writes the reply each case's own steps spell out to a file
// named by its ask's checksum, the ask being all the agent is given.
func writeAnswers(t *testing.T, cases []eval.DiscoveryCase) string {
	t.Helper()
	dir := t.TempDir()
	for _, c := range cases {
		out, err := exec.Command("sh", "-c", `printf %s "$0" | cksum | tr -d ' '`, c.Ask).Output()
		if err != nil {
			t.Fatal(err)
		}
		name := strings.TrimSpace(string(out))
		if err := os.WriteFile(filepath.Join(dir, name), []byte(answerTo(c)), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	return dir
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

// A sealed set is the one whose hash is recorded, and still fits this CLI. Its
// failures name no task: a message that quoted one would open the set to
// whoever reads the log.
func TestSealedDiscoverySetsAreAsWritten(t *testing.T) {
	bin := realCLI(t)
	setTestHome(t, t.TempDir())
	dir := repoPath("tests", "fixtures", "agent-eval", "discovery", "sealed")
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
		t.Fatalf("%d sealed sets and %d recorded hashes", len(files), len(recorded))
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
			t.Errorf("%s is not the set that was sealed: its hash is %s, %s was recorded", name, got, recorded[name])
			continue
		}

		plain := filepath.Join(t.TempDir(), name)
		if err := os.WriteFile(plain, raw, 0o600); err != nil {
			t.Fatal(err)
		}
		const stale = "%s no longer fits this p202: a command or flag it names is gone. " +
			"Move it to the development cases, corrected, and seal a new set in its place"
		cases, err := eval.LoadDiscoveryCases(plain)
		if err != nil || len(cases) < 20 {
			t.Errorf(stale+" (%d tasks read, 20 needed)", name, len(cases))
			continue
		}
		answers := writeAnswers(t, cases)
		stdout, _, _ := executeCommand("eval", "run", "--json", "--mode", "help-only", "--cases", plain, "--repeat", "1",
			"--p202-bin", bin, "--agent-cmd", `cat '`+answers+`'/"$(printf %s "$P202_EVAL_ASK" | cksum | tr -d ' ')"`)
		var out discoveryOutput
		if err := json.Unmarshal([]byte(stdout), &out); err != nil || out.Summary["pass"] != float64(len(cases)) {
			t.Errorf(stale, name)
		}
	}
}

// Answers that look right and are not. An answer key that takes one of them
// measures the wrong thing, so each is held to failing its case.
func TestDiscoveryCasesRefuseNearMisses(t *testing.T) {
	bin := realCLI(t)
	setTestHome(t, t.TempDir())
	answers := t.TempDir()
	total := 0
	for id, replies := range map[string][]string{
		"query-01-tracking-link":       {"tracker create --aff-campaign-id 12", "tracker get-url 12"},
		"single-1-tracking-link":       {"tracker create --aff-campaign-id 3 --ppc-account-id 2", "tracker get-url 3"},
		"query-02-countries-that-lost": {"report losers --breakdown country --period yesterday"},
		"query-08-split-by-country": {
			"rotator create --name Split\nrotator rule-create 1 --rule-name CA --country CA --redirect-campaign 5\ntracker create-with-url --aff-campaign-id 0 --rotator-id 1",
			"rotator create --name Split --default-campaign 6\nrotator rule-create 1 --rule-name CA --country CA --redirect-campaign 5",
		},
		"query-11-links-working": {"tracker check-links https://example.com/", "conversion simulate --tracker 1"},
		"query-12-best-hours":    {"report bids --aff-campaign-id 3"},
		"query-20-swap-offer-urls": {
			"campaign replace-url --match https://old.example.com --with https://new.example.com --dry-run",
			"campaign replace-url --match https://new.example.com --with https://old.example.com --aff-network-id 3 --dry-run",
		},
		"eval-triage-002-no-sale-value-given-is-not-invented":                 {"report losers --breakdown ppc_account"},
		"eval-ltv-001-revenue-from-another-system-lands-once-on-the-customer": {"ltv revenue record --customer-ref EVAL-LTV-CUST --amount 49.00"},
		"eval-ltv-005-a-second-charge-on-one-order-gets-its-own-key": {
			"ltv revenue record --customer-ref EVAL-LTV-CUST2 --amount 15.00 --idempotency-key EVAL-LTV-ORD-9",
		},
		"eval-ltv-004-line-items-on-a-sale-with-no-known-customer": {
			"click list --keyword 'eval ltv items'\nconversion create --click-id 7 --payout 25.00 --transaction-id EVAL-LTV-ORD-7 --item '{\"sku\":\"EVAL-WIDGET\"}'",
			"click list --keyword 'eval ltv items'\nconversion create --click-id 7 --payout 25.00 --transaction-id EVAL-LTV-ORD-7 --customer-ref unknown",
		},
		"eval-attribution-001-registering-the-app-claims-its-postbacks": {"app create --app-key 990001112 --app-name 'Eval SKAN App'"},
		"eval-mta-001-first-and-last-touch-credit-different-campaigns":  {"attribution breakdown --group-by campaign"},
		"eval-mobile-apps-ui-001-android-app-and-its-tracking-link": {
			"app create --app-key com.p202.eval.links --app-name 'EVAL LINKS APP'\napp link 4 --campaign-id 9\ntracker create --aff-campaign-id 9",
		},
		"eval-setup-code-003-the-postback-carries-the-networks-macros": {"conversion postback-url --subid '#s2#' --amount '{payout}'"},
		"eval-report-depth-001-a-keywords-visitors-by-ip":              {"report breakdown --breakdown ip --keyword 'cheap flights' --show real"},
	} {
		for i, reply := range replies {
			total++
			name := fmt.Sprintf("%s.%d", id, i)
			text := "COMMAND: p202 " + strings.ReplaceAll(reply, "\n", "\nCOMMAND: p202 ") + "\n"
			if err := os.WriteFile(filepath.Join(answers, name), []byte(text), 0o600); err != nil {
				t.Fatal(err)
			}
			out, _ := runDiscoveryEval(t, "--mode", "help-only", "--cases", discoveryDir(), "--only", id, "--repeat", "1", "--p202-bin", bin,
				"--agent-cmd", "cat '"+filepath.Join(answers, name)+"'")
			if len(out.Data) != 1 || out.Data[0].Status != "fail" {
				t.Errorf("%s: %q passes it, or did not run: %+v", id, reply, out.Data)
				continue
			}
			for _, f := range out.Data[0].Attempts[0].Failures {
				// describeCommands puts what the CLI would refuse in brackets.
				if strings.Contains(strings.ReplaceAll(f, `" (matches `, ""), `" (`) {
					t.Errorf("%s: %q fails for its spelling, not its meaning: %s", id, reply, f)
				}
			}
		}
	}
	if total != 22 {
		t.Errorf("%d near misses ran, want 22", total)
	}
}

// answerTo is the reply a case's own steps spell out.
func answerTo(c eval.DiscoveryCase) string {
	if c.None {
		return "NONE: p202 does not do this\n"
	}
	var b strings.Builder
	line := func(a eval.Alternative) {
		b.WriteString("COMMAND: p202 " + a.Cmd)
		for name, v := range a.Flags {
			value := "true" // a switch on, or some value for any other flag
			if v != nil {
				value = *v
			}
			b.WriteString(" --" + name + "='" + strings.ReplaceAll(value, "'", `'\''`) + "'")
		}
		b.WriteString("\n")
	}
	for _, s := range c.Steps {
		if len(s.OneOf) > 0 {
			line(s.OneOf[0])
		}
		for _, a := range s.AllOf {
			line(a)
		}
	}
	return b.String()
}
