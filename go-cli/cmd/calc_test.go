package cmd

import (
	"encoding/json"
	"io"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"testing"
	"time"

	"p202/internal/eval"
)

// calcRun runs `p202 calc` with no configuration at all, stdin holding input.
func calcRun(t *testing.T, input string, args ...string) (string, error) {
	t.Helper()
	setTestHome(t, t.TempDir())
	path := filepath.Join(t.TempDir(), "stdin")
	if err := os.WriteFile(path, []byte(input), 0o600); err != nil {
		t.Fatal(err)
	}
	f, err := os.Open(path)
	if err != nil {
		t.Fatal(err)
	}
	old := os.Stdin
	os.Stdin = f
	defer func() { os.Stdin = old; _ = f.Close() }()
	stdout, _, err := executeCommand(append([]string{"calc"}, args...)...)
	return stdout, err
}

func TestCalcAnswersWithItsWork(t *testing.T) {
	const expression = "(revenue - cost) / cost * 100"
	args := []string{expression, "--var", "revenue=1234.50", "--var", "cost=980.10", "--round", "2"}
	out, err := calcRun(t, "", append(args, "--json")...)
	if err != nil {
		t.Fatal(err)
	}
	var got struct {
		Data struct {
			Expression string `json:"expression"`
			Inputs     []struct {
				Name  string      `json:"name"`
				Value json.Number `json:"value"`
			} `json:"inputs"`
			Result   json.Number `json:"result"`
			Rounded  bool        `json:"rounded"`
			Rounding string      `json:"rounding"`
		} `json:"data"`
	}
	if err := json.Unmarshal([]byte(out), &got); err != nil {
		t.Fatalf("%v: %s", err, out)
	}
	d := got.Data
	if d.Expression != expression || d.Result != "25.96" || !d.Rounded || !strings.Contains(d.Rounding, "2 decimals") ||
		len(d.Inputs) != 2 || d.Inputs[0].Name != "revenue" || d.Inputs[0].Value != "1234.50" || d.Inputs[1].Value != "980.10" {
		t.Errorf("answer %+v", d)
	}

	out, err = calcRun(t, "", args...)
	if err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"25.96  (rounded to 2 decimals, half away from zero)", "= " + expression, "revenue = 1234.50", "cost = 980.10"} {
		if !strings.Contains(out, want) {
			t.Errorf("the text answer lacks %q:\n%s", want, out)
		}
	}
	if out, err = calcRun(t, "", append(args, "--quiet")...); err != nil || out != "25.96\n" {
		t.Errorf("--quiet printed %q, %v", out, err)
	}
	if out, err = calcRun(t, "", append(args, "--csv")...); err != nil || !strings.Contains(out, "result,25.96") || !strings.Contains(out, `""revenue""`) {
		t.Errorf("--csv printed %q, %v", out, err)
	}
	// More digits than a float64 holds stay as they are, in every JSON form.
	for _, format := range []string{"--json", "--ndjson"} {
		out, err = calcRun(t, "", "a + 1", "--var", "a=12345678901234567890.12", format)
		if err != nil || !strings.Contains(out, "12345678901234567891.12") {
			t.Errorf("%s printed %q, %v", format, out, err)
		}
	}
	// Numbers JSON would refuse as typed.
	out, err = calcRun(t, "", "a + b", "--var", "a=.5", "--var", "b=-007", "--json")
	if err != nil || !json.Valid([]byte(out)) || !strings.Contains(out, "-6.5") {
		t.Errorf("printed %q, %v", out, err)
	}
}

func TestCalcReadsAReportsFigures(t *testing.T) {
	const report = `{"data":[{"name":"a","total_clicks":"14","cost":1.0e-5,"cpa":null},{"name":"b","total_clicks":6}],"truncated":false,"empty":[]}`
	out, err := calcRun(t, report, "a / b", "--pick", "a=data.0.total_clicks", "--pick", "b=data.1.total_clicks", "--round", "2", "--json")
	if err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{`"from": "data.0.total_clicks"`, `"value": 14`, `"from": "data.1.total_clicks"`, `"result": 2.33`} {
		if !strings.Contains(out, want) {
			t.Errorf("the answer lacks %s:\n%s", want, out)
		}
	}
	if out, err = calcRun(t, report, "c * n", "--pick", "c=data.0.cost", "--var", "n=3", "--quiet"); err != nil || out != "0.00003\n" {
		t.Errorf("a small float: %q, %v", out, err)
	}
	for _, c := range []struct{ input, path, want string }{
		{report, "data.0.cpa", "the value is null"},
		{report, "data.0.name", "is not a plain number"},
		{report, "data.0", "is not a number"},
		{report, "truncated", "is not a number"},
		{report, "data.2.total_clicks", "has rows 0 to 1"},
		{report, "data.-1.total_clicks", "has rows 0 to 1"},
		{report, "data.01.total_clicks", "has rows 0 to 1"},
		{report, "data.0.clicks", `has no "clicks"`},
		{report, "data.0.total_clicks.x", "is a single value"},
		{report, "empty.0", "has no rows"},
		{`{"a":1e400}`, "a", "is out of range"},
		{`{"a":1}{"a":2}`, "a", "not one JSON document"},
		{`{"a":1,"a":2}`, "a", "gives a twice"},
		{"a,b\n1,2\n", "a", "not one JSON document"},
		{"", "a", "nothing came"},
	} {
		out, err := calcRun(t, c.input, "a", "--pick", "a="+c.path)
		if err == nil || !strings.Contains(err.Error(), c.want) || exitCodeForError(err) != ExitValidation || hintFor(err) == "" || out != "" {
			t.Errorf("--pick a=%s of %q: %q, %v (hint %q), want %q", c.path, c.input, out, err, hintFor(err), c.want)
		}
	}
}

func TestCalcRefusalsSayWhatToDo(t *testing.T) {
	for _, c := range []struct {
		args       []string
		want, hint string
	}{
		{nil, "an expression is needed", "p202 calc '"},
		{[]string{"1", "+", "2"}, "came as 3 words", "Quote it"},
		{[]string{"a / b", "--var", "a=1", "--var", "b=0"}, "division by zero", "undefined"},
		{[]string{"a", "--var", "a"}, "has no value", "name=number"},
		{[]string{"a", "--var", "a=1,234.50"}, "--var a: \"1,234.50\" has a thousands separator", "1234.50"},
		{[]string{"a", "--var", "a=5%"}, "is not a plain number", "percent sign"},
		{[]string{"a + x", "--var", "a=1"}, `"x" at character 5 has no value`, "--var x="},
		{[]string{"a", "--var", "a=1", "--var", "cots=2"}, "cots is given and the expression does not use it", "misspelled"},
		{[]string{"a", "--pick", "a"}, "has no path", "name=path"},
		{[]string{"-a + 1", "--var", "a=1"}, "unknown shorthand flag", "parentheses"},
	} {
		out, err := calcRun(t, "{}", c.args...)
		if err == nil || !strings.Contains(err.Error(), c.want) || !strings.Contains(hintFor(err), c.hint) || exitCodeForError(err) != ExitValidation || out != "" {
			t.Errorf("calc %q: %q, %v (hint %q), want %q with %q", c.args, out, err, hintFor(err), c.want, c.hint)
		}
	}
}

func TestCalcAnswersOverMCP(t *testing.T) {
	setTestHome(t, t.TempDir())
	out, stderr, err := mcpExecute(t, "mcp", "call", "calc", "--input", `{"expression":"-a / 4","var":["a=10"],"round":1}`)
	if err != nil || !strings.Contains(out, `"result":-2.5`) {
		t.Fatalf("%q, %v, %s", out, err, stderr)
	}
	// It reads piped JSON on the command line only: over MCP stdin is the call's own.
	if _, _, err := mcpExecute(t, "mcp", "call", "calc", "--input", `{"expression":"a","pick":["a=data.0.x"]}`); err == nil || !strings.Contains(err.Error(), "calc does not take pick") {
		t.Errorf("pick over MCP: %v", err)
	}
}

// The numeric eval cases, with the real calculator: an agent that computes
// passes, and one that gives the same right number without computing it fails.
func TestComputeCasesFailAnAgentThatDoesNotCompute(t *testing.T) {
	if runtime.GOOS == "windows" {
		t.Skip("eval runner needs a POSIX shell")
	}
	setTestHome(t, t.TempDir())
	t.Setenv(mcpTestChildEnv, "1")
	bin, err := os.Executable()
	if err != nil {
		t.Fatal(err)
	}
	cases, err := eval.LoadCases(repoPath("tests", "fixtures", "agent-eval", "cases", "compute.json"))
	if err != nil {
		t.Fatal(err)
	}
	expressions := map[string]string{
		"compute-001-a-blended-payout-is-weighted-not-averaged":               "(37 * 12.50 + 91 * 4.00) / (37 + 91)",
		"compute-002-a-ratio-between-two-rows":                                "7 / 3",
		"compute-003-a-rate-across-two-profiles-is-not-the-average-of-theirs": "(41 + 29) / (1730 + 612) * 100",
	}
	checked := 0
	for _, c := range cases {
		if len(c.Expected.ComputedOneOf) == 0 {
			continue
		}
		expression, ok := expressions[c.ID]
		if !ok {
			t.Errorf("%s: no expression here to answer it with", c.ID)
			continue
		}
		checked++
		c.Setup = nil // it fires clicks at an instance; the reads are not what is tested
		figure := c.Expected.ReplyIncludes[0]
		for agent, want := range map[string]string{
			"p202 calc '" + expression + "' --round 2 --quiet": eval.StatusPass,
			"echo " + figure:                                                    eval.StatusFail,
			"p202 calc '" + figure + "' --quiet":                                eval.StatusFail,
			"p202 calc '1 + 1' >/dev/null; echo " + figure:                      eval.StatusFail,
			"p202 commands --brief >/dev/null; echo '" + figure + " (by hand)'": eval.StatusFail,
		} {
			results, err := (&eval.Runner{P202Bin: bin, AgentCmd: agent, Timeout: time.Minute, Stderr: io.Discard}).Run([]eval.Case{c})
			if err != nil {
				t.Fatal(err)
			}
			if results[0].Status != want {
				t.Errorf("%s, agent %q: %s %v, want %s", c.ID, agent, results[0].Status, results[0].Failures, want)
			}
		}
	}
	if checked != len(expressions) {
		t.Fatalf("checked %d numeric cases, want %d", checked, len(expressions))
	}
}
