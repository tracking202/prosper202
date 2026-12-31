package cmd

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	osexec "os/exec"
	"sort"
	"strings"
	"sync"
	"sync/atomic"

	"p202/internal/api"
	configpkg "p202/internal/config"
	"p202/internal/shell"

	"github.com/spf13/cobra"
)

type execResult struct {
	Profile  string
	Stdout   string
	Stderr   string
	ExitCode int
	Err      error
}

type execCall struct {
	Profile   string
	SubArgs   []string
	ForceJSON bool
}

var execProfileRunner = defaultExecProfileRunner

var execCmd = &cobra.Command{
	Use:                "exec [flags] -- <subcommand...>",
	Short:              "Run a subcommand across multiple profiles",
	DisableFlagParsing: false,
	Args:               cobra.ArbitraryArgs,
	RunE: func(cmd *cobra.Command, args []string) error {
		profiles, err := resolveMultiProfiles(cmd)
		if err != nil {
			return err
		}
		if len(profiles) == 0 {
			return validationError("exec requires one of --all-profiles, --profiles, or --group").WithHint("Example: `p202 exec --all-profiles -- campaign list --limit 5`.")
		}

		subArgs := append([]string(nil), args...)
		if len(subArgs) == 0 {
			return validationError("exec requires a subcommand after --").WithHint("Put the command to run after a literal `--`, e.g. `p202 exec --profiles prod,staging -- report summary --period today`.")
		}
		if strings.TrimSpace(os.Getenv(execProfileEnv)) != "" {
			return &api.RequestError{Kind: "validation", Op: "task_target_profile", Err: errors.New("exec cannot run inside an exec child, which keeps the one profile it was given; nothing was sent. Run the inner command directly")}
		}
		if subArgs[0] == "exec" {
			return validationError("recursive exec invocation is not allowed").WithHint("Run the inner command directly after `--`; do not nest `exec` inside `exec`.")
		}

		// Each child must use the profile named in its result.
		for _, arg := range subArgs {
			if arg == "--" {
				break
			}
			if name, _, _ := strings.Cut(arg, "="); name == "--profile" {
				return &api.RequestError{Kind: "validation", Op: "task_target_profile", Err: errors.New("remove --profile from the subcommand and choose profiles with exec --profiles. Compare whoami before retrying")}
			}
		}

		concurrency, _ := cmd.Flags().GetInt("concurrency")
		if concurrency < 1 {
			return validationError("--concurrency must be at least 1")
		}
		if concurrency > len(profiles) {
			concurrency = len(profiles)
		}

		// A pin can come from either process, including an inner MCP
		// argument or shell command. Finish each check before starting
		// another profile when an approval can be in force.
		if _, bound := api.TaskBinding(); bound || execCanBind(subArgs) {
			concurrency = 1
		}
		var stopped atomic.Bool
		jobs := make(chan string, len(profiles))
		resultsCh := make(chan execResult, len(profiles))
		var wg sync.WaitGroup

		for i := 0; i < concurrency; i++ {
			wg.Add(1)
			go func() {
				defer wg.Done()
				for profile := range jobs {
					if stopped.Load() {
						return
					}
					result := execProfileRunner(execCall{
						Profile:   profile,
						SubArgs:   subArgs,
						ForceJSON: jsonOutput,
					})
					if api.IsTargetRefusal(result.Err) {
						stopped.Store(true)
					}
					resultsCh <- result
				}
			}()
		}

		for _, profile := range profiles {
			jobs <- profile
		}
		close(jobs)

		wg.Wait()
		close(resultsCh)

		resultMap := map[string]execResult{}
		anyFailed := false
		for result := range resultsCh {
			resultMap[result.Profile] = result
			if result.Err != nil || result.ExitCode != 0 {
				anyFailed = true
			}
		}

		sortedProfiles := append([]string(nil), profiles...)
		sort.Strings(sortedProfiles)

		if jsonOutput {
			payload := map[string]interface{}{
				"results": map[string]interface{}{},
				"errors":  map[string]string{},
			}

			resultsObj := payload["results"].(map[string]interface{})
			errorsObj := payload["errors"].(map[string]string)
			for _, profile := range sortedProfiles {
				result, ran := resultMap[profile]
				if !ran {
					resultsObj[profile] = map[string]string{"status": "not_attempted"}
					continue
				}
				entry := map[string]interface{}{
					"exit_code": result.ExitCode,
					"stdout":    result.Stdout,
					"stderr":    result.Stderr,
				}

				if stopped.Load() {
					entry["status"] = execStatus(result)
				}
				var parsed interface{}
				if strings.TrimSpace(result.Stdout) != "" && json.Unmarshal([]byte(result.Stdout), &parsed) == nil {
					entry["output"] = parsed
				}
				resultsObj[profile] = entry
				if result.Err != nil {
					errorsObj[profile] = result.Err.Error()
				} else if result.ExitCode != 0 {
					errorsObj[profile] = fmt.Sprintf("exit code %d", result.ExitCode)
				}
			}

			data, err := json.Marshal(payload)
			if err != nil {
				return fmt.Errorf("encoding output: %w", err)
			}
			if err := render(data); err != nil {
				return err
			}

			if anyFailed {
				return execFailure(resultMap)
			}
			return nil
		}

		for _, profile := range sortedProfiles {
			result, ran := resultMap[profile]
			fmt.Printf("=== %s ===\n", profile)
			if !ran {
				fmt.Println("not_attempted")
				continue
			}
			if stopped.Load() {
				fmt.Println(execStatus(result))
			}
			if strings.TrimSpace(result.Stdout) != "" {
				fmt.Println(strings.TrimRight(result.Stdout, "\n"))
			}
			if strings.TrimSpace(result.Stderr) != "" {
				fmt.Println(strings.TrimRight(result.Stderr, "\n"))
			}
			if result.Err != nil {
				fmt.Printf("error: %v\n", result.Err)
			}
			if result.ExitCode != 0 {
				fmt.Printf("exit code: %d\n", result.ExitCode)
			}
			fmt.Println()
		}

		if anyFailed {
			return execFailure(resultMap)
		}
		return nil
	},
}

func execCanBind(args []string) bool {
	for _, arg := range args {
		name, _, _ := strings.Cut(arg, "=")
		if name == "mcp" || name == "shell" || strings.ReplaceAll(name, "_", "-") == "--task-target" {
			return true
		}
	}
	return false
}

func execStatus(r execResult) string {
	switch {
	case api.IsTargetWriteUnconfirmed(r.Err):
		return "unconfirmed"
	case api.IsTargetRefusal(r.Err):
		return "refused"
	case r.Err != nil || r.ExitCode != 0:
		return "failed"
	default:
		return "completed"
	}
}

// execFailure is the parent's error for a run with failed children: the
// licence refusal (category licence, exit 6, the licence hint) when every
// failed child exited for it, so the contract the children honoured survives
// the process boundary; the generic failure otherwise.
func execFailure(results map[string]execResult) error {
	failed, refused, limited := 0, 0, 0
	var limitedProfiles []string
	for _, r := range results {
		if api.IsTargetRefusal(r.Err) {
			return fmt.Errorf("stopped at profile %s (%s), remaining profiles not attempted: %w", r.Profile, execStatus(r), r.Err)
		}
		if r.Err == nil && r.ExitCode == 0 {
			continue
		}
		failed++
		switch r.ExitCode {
		case ExitLicence:
			refused++
		case ExitRateLimited:
			limited++
			limitedProfiles = append(limitedProfiles, r.Profile)
		}
	}
	if failed > 0 && refused == failed {
		return licenceRefusalError(fmt.Sprintf("%d of %d selected profiles failed, each refused the CLI: its install's ClickServer API key needs to be an active free ClickServer licence", failed, len(results)))
	}
	if failed > 0 && limited == failed {
		// Rate limits keep their exit code across the boundary too; running
		// exec again would repeat what the other profiles already did.
		sort.Strings(limitedProfiles)
		return &CLIError{Category: "rate_limited", ExitCode: ExitRateLimited,
			Message: fmt.Sprintf("%d of %d selected profiles failed, each rate limited by its install", failed, len(results)),
			Hint: fmt.Sprintf("Nothing in the command is wrong. Wait the seconds each profile's error names, then run it for those profiles only: `p202 exec --profiles %s -- …`; the other profiles already ran it.",
				strings.Join(limitedProfiles, ","))}
	}
	return fmt.Errorf("one or more profiles failed")
}

// execProfileEnv names the profile a child's result is labelled with. A
// flag, a shell body or `use` inside the child cannot replace it.
const execProfileEnv = configpkg.ExecProfileEnv

func refuseExecProfileChange(profile, group string) error {
	assigned := strings.TrimSpace(os.Getenv(execProfileEnv))
	if assigned == "" {
		return nil
	}
	profile = strings.TrimSpace(profile)
	if strings.TrimSpace(group) == "" && (profile == "" || profile == assigned) {
		return nil
	}
	return &api.RequestError{Kind: "validation", Op: "task_target_profile", Err: fmt.Errorf(
		"exec runs this command for profile %q, so it cannot select another profile or group; nothing further was sent. "+
			"Remove --profile, --group and `use` from the command and choose profiles with exec --profiles. Compare whoami before retrying", assigned)}
}

// refuseExecScriptProfileChange reads a whole shell script before its first
// command runs, so a profile change later in it stops nothing half done.
func refuseExecScriptProfileChange(commands []string) error {
	if strings.TrimSpace(os.Getenv(execProfileEnv)) == "" {
		return nil
	}
	for _, line := range commands {
		tokens, err := shell.TokenizeLine(scriptAssignedCommand(line))
		if err != nil {
			return &api.RequestError{Kind: "validation", Op: "task_target_profile", Err: fmt.Errorf(
				"cannot read %q to confirm it keeps the profile exec assigned (%w); nothing was sent", line, err)}
		}
		if len(tokens) >= 2 && strings.EqualFold(tokens[0], "use") {
			if err := refuseExecProfileChange(strings.Join(tokens[1:], " "), ""); err != nil {
				return err
			}
		}
		command := scriptCommand(tokens)
		endpoints := command != nil && syncEndpointCommands[command]
		lists := command != nil && command.Flags().Lookup("profiles") != nil
		for j, tok := range tokens {
			name, value, inline := strings.Cut(tok, "=")
			if strings.HasPrefix(name, "--") {
				name = "--" + strings.ReplaceAll(name[2:], "_", "-")
			}
			list := lists && name == "--profiles"
			if lists && name == "--all-profiles" && (!inline || value != "false") {
				return refuseExecProfileChange("", "--all-profiles")
			}
			if name != "--profile" && name != "--group" && !list && (!endpoints || !syncEndpointFlags[name]) {
				continue
			}
			if !inline {
				value = ""
				if j+1 < len(tokens) {
					value = tokens[j+1]
				}
			}
			group := ""
			if name == "--group" {
				value, group = "", "--group"
			}
			if list {
				for _, p := range strings.Split(value, ",") {
					if err := refuseExecProfileChange(strings.TrimSpace(p), ""); err != nil {
						return err
					}
				}
				continue
			}
			if err := refuseExecProfileChange(value, group); err != nil {
				return err
			}
		}
	}
	return nil
}

// syncEndpointFlags name profiles only on the commands below; elsewhere --to
// can be a date (update), so they are read only on those.
var syncEndpointFlags = map[string]bool{"--from": true, "--to": true, "--source": true, "--target": true}

// syncEndpointCommands are every command addSyncFlags or diff gives the
// endpoint flags to. Filled in init, after those commands exist.
var syncEndpointCommands map[*cobra.Command]bool

func init() {
	syncEndpointCommands = map[*cobra.Command]bool{syncCmd: true, syncStatusCmd: true, syncHistoryCmd: true, reSyncCmd: true, diffCmd: true}
}

// scriptAssignedCommand is the command a shell line runs: for `$name=cmd`
// and `$name = cmd` alike, the text after the first =, as the shell splits it.
func scriptAssignedCommand(line string) string {
	line = strings.TrimSpace(line)
	if strings.HasPrefix(line, "$") {
		if _, cmdStr, ok := strings.Cut(line, "="); ok {
			return strings.TrimSpace(cmdStr)
		}
	}
	return line
}

// scriptCommand resolves the command a script line runs the way Execute
// does (aliases included), skipping a leading p202. Assignments are split
// off first, by scriptAssignedCommand.
func scriptCommand(tokens []string) *cobra.Command {
	i := 0
	if i < len(tokens) && tokens[i] == "p202" {
		i++
	}
	command, _, err := flagRoot.Find(tokens[i:])
	if err != nil {
		return nil
	}
	return command
}

// execChildArgs builds the argv for one profile's child process. Split out
// so the flags that must survive the process boundary are testable: a child
// inherits none of the parent's, and --staged silently not crossing would
// turn a proposal into a performed write.
func execChildArgs(call execCall) []string {
	args := []string{"--profile", call.Profile}
	if call.ForceJSON {
		args = append(args, "--json")
	}
	if api.StagedMode() {
		args = append(args, "--staged")
	}
	return append(args, call.SubArgs...)
}

func defaultExecProfileRunner(call execCall) execResult {
	executable, err := os.Executable()
	if err != nil {
		return execResult{Profile: call.Profile, ExitCode: 1, Err: err}
	}

	command := osexec.Command(executable, execChildArgs(call)...)
	extra := append(execChildEnv(call), "P202_EXEC_CHILD=1", execProfileEnv+"="+call.Profile)
	// A persistent flag on the child could be overridden in the inner
	// command. Pin through the environment, just as for an approved batch.
	if target, _ := api.TaskBinding(); target != "" {
		extra = append(extra, "P202_TASK_TARGET="+target)
	}
	command.Env = append(os.Environ(), extra...)
	// Capture stdout and stderr into distinct buffers so per-profile JSON on
	// stdout parses cleanly and stderr (warnings, hints) is reported separately
	// instead of being mixed in by CombinedOutput().
	var stdoutBuf, stderrBuf bytes.Buffer
	command.Stdout = &stdoutBuf
	command.Stderr = &stderrBuf
	err = command.Run()
	result := execResult{
		Profile: call.Profile,
		Stdout:  stdoutBuf.String(),
		Stderr:  stderrBuf.String(),
	}
	if err == nil {
		return result
	}

	result.ExitCode = 1
	result.Err = err
	var exitErr *osexec.ExitError
	if errors.As(err, &exitErr) {
		result.ExitCode = exitErr.ExitCode()
		result.Err = execChildError(result.Stderr, err)
	}
	return result
}

// Children emit a typed error envelope for a target stop even when
// stdout is a table. Ignore warnings printed before that final line.
func execChildError(stderr string, fallback error) error {
	var envelope struct {
		Error struct {
			Stop                    string `json:"task_target_stop"`
			Category, Message, Hint string
		}
	}
	line := strings.TrimSpace(stderr)
	if json.Unmarshal([]byte(line[strings.LastIndexByte(line, '\n')+1:]), &envelope) != nil {
		return fallback
	}
	e := envelope.Error
	op := "task_target_child"
	switch e.Stop {
	case "unconfirmed":
		op = "task_target_write_redirect"
	case "refused":
	default:
		return fallback
	}
	return &api.RequestError{Kind: e.Category, Op: op, Err: errors.New(strings.TrimSpace(e.Message + " " + e.Hint))}
}

func init() {
	execCmd.Flags().Int("concurrency", 5, "Number of concurrent profile executions")
	addMultiProfileFlags(execCmd)
	rootCmd.AddCommand(execCmd)
}
