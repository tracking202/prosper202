package cmd

import (
	"encoding/json"
	"fmt"
	"os"
	"strings"
	"time"

	"p202/internal/eval"

	"github.com/spf13/cobra"
	"github.com/spf13/pflag"
)

var evalCmd = &cobra.Command{
	Use:   "eval",
	Short: "Behavioral evals for an agent that operates this instance",
}

var evalRunCmd = &cobra.Command{
	Use:   "run",
	Short: "Run eval cases against a pluggable agent command",
	Long: "Run behavioral snapshot evals: for each case the runner performs the setup\n" +
		"commands, hands the ask to --agent-cmd (stdin and $P202_EVAL_ASK), captures\n" +
		"every `p202` invocation the agent makes (a PATH shim — no adapter needed),\n" +
		"re-reads instance state, and grades the case's expectations. Cases follow\n" +
		"the shape in .claude/skills/p202-agent-evals/SKILL.md; a starter file ships\n" +
		"in tests/fixtures/agent-eval/cases/.\n\n" +
		"The agent command must read the ask, drive `p202` (the one on PATH — that\n" +
		"is the capture shim), print the agent's reply to stdout, and exit 0.\n" +
		"The shim records each command's exit status: runs_one_of credits only a\n" +
		"command that exited 0 (or the case's runs_one_of_exit, or 5 under its\n" +
		"runs_one_of_partial), and names the status of a matching command that\n" +
		"failed; never_runs counts every attempt. Each result's commands_failed\n" +
		"counts what did not exit 0.\n" +
		"computed_one_of names figures one of which a command that exited 0 must\n" +
		"have printed (a report, or `p202 calc`) and not been given: an agent that\n" +
		"worked the figure out itself fails, however right it is.\n" +
		"Rubric grading is optional: --judge-cmd receives {id, ask, rubric, reply,\n" +
		"commands, runs} as JSON on stdin (runs: each command with its exit_code)\n" +
		"and must print a line starting with PASS or FAIL; without it, rubric\n" +
		"cases report needs_judge instead of pass.\n\n" +
		"With --mode the run measures whether an agent that has never used p202\n" +
		"finds the command, and needs no server. --cases then holds discovery cases\n" +
		"(tests/fixtures/agent-eval/discovery/): the agent gets instructions and the\n" +
		"task on stdin and in $P202_EVAL_PROMPT, runs in an empty directory, and\n" +
		"answers with a `COMMAND: p202 …` line per command it would run, or\n" +
		"`NONE: <why>`. In help-only mode the shim runs --help, help, search and\n" +
		"commands and refuses the rest (exit 64); in web-only and memory-only it\n" +
		"refuses every call. What else the agent may use is up to --agent-cmd:\n" +
		"switch its file and web tools off, or the figures mean nothing. Each case\n" +
		"runs --repeat times, and `summary` holds the pass rate, the mean, median and\n" +
		"90th-percentile calls, and the bytes of help read.\n\n" +
		"Exit codes: 0 when nothing failed; 5 (partial_failure) when cases failed\n" +
		"or errored — results are still on stdout.",
	Example: "  p202 eval run --cases tests/fixtures/agent-eval/cases/ --agent-cmd './my-agent'\n" +
		"  p202 eval run --mode help-only --cases tests/fixtures/agent-eval/discovery/ \\\n" +
		"    --agent-cmd '/path/to/my-agent \"$P202_EVAL_PROMPT\"' --json",
	Args: cobra.NoArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		casesPath, _ := cmd.Flags().GetString("cases")
		if strings.TrimSpace(casesPath) == "" {
			return validationError("--cases is required").
				WithHint("Point it at a case file or directory; tests/fixtures/agent-eval/cases/ ships a starter, and the p202-agent-evals skill documents the shape.")
		}
		agentCmd, _ := cmd.Flags().GetString("agent-cmd")
		if strings.TrimSpace(agentCmd) == "" {
			return validationError("--agent-cmd is required").
				WithHint("Pass the shell command that runs your agent: it reads the ask (stdin or $P202_EVAL_ASK), drives `p202`, prints the agent's reply to stdout, and exits 0.")
		}

		mode, _ := cmd.Flags().GetString("mode")
		if mode == "" && cmd.Flags().Changed("repeat") {
			return validationError("--repeat runs discovery cases, which need --mode").
				WithHint("Add --mode help-only (or web-only, memory-only) with discovery cases, or drop --repeat.")
		}
		runner, err := evalRunner(cmd, agentCmd)
		if err != nil {
			return err
		}
		if mode != "" {
			return runDiscovery(cmd, runner, casesPath, mode)
		}

		cases, err := eval.LoadCases(casesPath)
		if err != nil {
			return withHint(fmt.Errorf("loading cases: %w", err),
				"Case files are JSON (an array, or {\"cases\":[...]}); the p202-agent-evals skill documents every field.")
		}

		cases, err = filterCases(cmd, cases, func(c eval.Case) (string, string) { return c.ID, c.Priority })
		if err != nil {
			return err
		}

		results, err := runner.Run(cases)
		if err != nil {
			return withHint(fmt.Errorf("eval run: %w", err),
				"Check --p202-bin points at a p202 binary and that a POSIX `sh` is available.")
		}

		summary := eval.Summarize(results)
		encoded, err := json.Marshal(map[string]interface{}{
			"data":    results,
			"summary": summary,
		})
		if err != nil {
			return fmt.Errorf("encoding results: %w", err)
		}
		if err := render(encoded); err != nil {
			return err
		}

		if summary.NeedsJudge > 0 && strings.TrimSpace(runner.JudgeCmd) == "" {
			fmt.Fprintf(os.Stderr, "Note: %d case(s) have a rubric and need --judge-cmd to fully pass.\n", summary.NeedsJudge)
		}
		if failed := summary.Fail + summary.Error; failed > 0 {
			return partialFailureError("%d of %d eval cases failed", failed, summary.Total).
				WithHint("Each failing result's `failures` lines name the expectation that broke; rerun one case with --only <id> while iterating.")
		}
		return nil
	},
}

// evalRunner is the runner the flags describe.
func evalRunner(cmd *cobra.Command, agentCmd string) (*eval.Runner, error) {
	p202Bin, _ := cmd.Flags().GetString("p202-bin")
	if strings.TrimSpace(p202Bin) == "" {
		self, err := os.Executable()
		if err != nil {
			return nil, validationError("cannot locate the p202 binary: %v", err).
				WithHint("Pass it explicitly with --p202-bin.")
		}
		p202Bin = self
	}
	timeoutSecs, _ := cmd.Flags().GetInt("timeout")
	if timeoutSecs < 1 {
		return nil, validationError("--timeout must be at least 1 second")
	}
	judgeCmd, _ := cmd.Flags().GetString("judge-cmd")
	return &eval.Runner{
		P202Bin:  p202Bin,
		AgentCmd: agentCmd,
		JudgeCmd: judgeCmd,
		Timeout:  time.Duration(timeoutSecs) * time.Second,
		Stderr:   os.Stderr,
	}, nil
}

// runDiscovery is eval run with --mode.
func runDiscovery(cmd *cobra.Command, runner *eval.Runner, casesPath, mode string) error {
	if strings.TrimSpace(runner.JudgeCmd) != "" {
		return validationError("--judge-cmd grades a rubric, and discovery cases have none").
			WithHint("Drop --judge-cmd, or drop --mode to run behavioral cases.")
	}
	repeat, _ := cmd.Flags().GetInt("repeat")
	if repeat < 1 {
		return validationError("--repeat must be at least 1")
	}
	cases, err := eval.LoadDiscoveryCases(casesPath)
	if err != nil {
		refused := validationError("loading discovery cases: %v", err)
		refused.Cause = err
		return refused.WithHint("With --mode, --cases holds discovery cases (tests/fixtures/agent-eval/discovery/); its README documents the shape. Behavioral cases run without --mode.")
	}
	cases, err = filterCases(cmd, cases, func(c eval.DiscoveryCase) (string, string) { return c.ID, c.Priority })
	if err != nil {
		return err
	}
	results, err := runner.RunDiscovery(cases, mode, repeat)
	if err != nil {
		return withHint(fmt.Errorf("eval run --mode %s: %w", mode, err),
			"Check --p202-bin points at the p202 the cases were written for, and that a POSIX `sh` is available.")
	}
	summary := eval.SummarizeDiscovery(results, mode, repeat)
	encoded, err := json.Marshal(map[string]interface{}{"data": results, "summary": summary})
	if err != nil {
		return fmt.Errorf("encoding results: %w", err)
	}
	if err := render(encoded); err != nil {
		return err
	}
	if missed := summary.Fail + summary.Error; missed > 0 {
		return partialFailureError("%d of %d discovery cases failed at least one of %d attempts", missed, summary.Total, repeat).
			WithHint("Each attempt's `failures` say what the answer lacked and `runs` what the agent read; rerun one case with --only <id>.")
	}
	return nil
}

// filterCases applies --only and --priority; key gives a case's id and
// priority. Selecting nothing is an error — a silently empty run would read
// as a pass.
func filterCases[T any](cmd *cobra.Command, cases []T, key func(T) (id, priority string)) ([]T, error) {
	// GetStringArray round-trips through CSV, which turns a sole `--only ""`
	// into no values at all; read the values as given.
	var only []string
	if f := cmd.Flags().Lookup("only"); f != nil && f.Changed {
		only = f.Value.(pflag.SliceValue).GetSlice()
		if len(only) == 0 {
			only = []string{""}
		}
	}
	priorities, _ := cmd.Flags().GetString("priority")

	if len(only) > 0 {
		wanted := map[string]bool{}
		for _, value := range only {
			named := false
			for _, id := range strings.Split(value, ",") {
				if trimmed := strings.TrimSpace(id); trimmed != "" {
					wanted[trimmed], named = true, true
				}
			}
			// A value that names no id (`--only "$UNSET"`) must not read as one filter fewer.
			if !named {
				return nil, validationError("--only was given an empty value").
					WithHint("Omit --only to run every case, or name case ids: `--only a,b` or `--only a --only b`.")
			}
		}
		var kept []T
		for _, c := range cases {
			if id, _ := key(c); wanted[id] {
				kept = append(kept, c)
				delete(wanted, id)
			}
		}
		if len(wanted) > 0 {
			missing := make([]string, 0, len(wanted))
			for id := range wanted {
				missing = append(missing, id)
			}
			return nil, validationError("--only names unknown case id(s): %s", strings.Join(missing, ", ")).
				WithHint("Case ids come from the `id` field of the case files.")
		}
		cases = kept
	}

	if strings.TrimSpace(priorities) != "" {
		wanted := map[string]bool{}
		for _, p := range strings.Split(priorities, ",") {
			if trimmed := strings.TrimSpace(strings.ToLower(p)); trimmed != "" {
				wanted[trimmed] = true
			}
		}
		var kept []T
		for _, c := range cases {
			if _, priority := key(c); wanted[priority] {
				kept = append(kept, c)
			}
		}
		cases = kept
	}

	if len(cases) == 0 {
		return nil, validationError("the filters selected no cases").
			WithHint("Loosen --only/--priority; an empty run must not read as a pass.")
	}
	return cases, nil
}

func init() {
	evalRunCmd.Flags().String("cases", "", "Case file or directory of *.json case files (required)")
	evalRunCmd.Flags().String("agent-cmd", "", "Shell command that runs the agent under test (required)")
	evalRunCmd.Flags().String("judge-cmd", "", "Shell command that grades rubrics (stdin: JSON; stdout: PASS/FAIL verdict)")
	evalRunCmd.Flags().Int("timeout", 300, "Per-command timeout in seconds (agent, setup, checks)")
	evalRunCmd.Flags().String("p202-bin", "", "Real p202 binary the capture shim execs (default: this binary)")
	evalRunCmd.Flags().StringArray("only", nil, "Case ids to run, comma-separated (repeatable)")
	evalRunCmd.Flags().String("mode", "", "Run discovery cases, where the agent may use only")
	enumFlag(evalRunCmd, "mode", newEnum(eval.Modes))
	evalRunCmd.Flags().Int("repeat", 3, "Attempts per discovery case, since one run of a model is noisy (with --mode)")
	evalRunCmd.Flags().String("priority", "", "Priorities to run")
	enumFlag(evalRunCmd, "priority", newEnum(eval.Priorities, enumList(), enumFoldCase()))

	evalCmd.AddCommand(evalRunCmd)
	rootCmd.AddCommand(evalCmd)
}
