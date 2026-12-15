package cmd

import (
	"bufio"
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"strings"

	"p202/internal/api"
	configpkg "p202/internal/config"
	"p202/internal/shell"

	"github.com/spf13/cobra"
)

var shellCmd = &cobra.Command{
	Use:   "shell",
	Short: "Interactive shell with session state and batch execution",
	Long: `Start an interactive shell for running multiple commands in a persistent session.

Features:
  - Session state: command results stored in $_ (last result)
  - Profile switching: "use <profile>" changes active profile without restarting
  - Batch mode: -c "cmd1; cmd2" or piped stdin for AI agent integration
  - Non-fatal errors: errors display but don't exit the session

Requires a valid API key. Access is verified against the server capabilities endpoint.

Examples:
  p202 shell                              # interactive mode
  p202 shell -c "campaign list; health"   # batch: run commands and exit
  echo "health" | p202 shell              # batch: read from stdin
  p202 shell --script commands.txt        # batch: read from file`,
	RunE: runShell,
}

func runShell(cmd *cobra.Command, args []string) error {
	if err := verifyShellAccess(); err != nil {
		return err
	}

	batchCmd, _ := cmd.Flags().GetString("command")
	scriptFile, _ := cmd.Flags().GetString("script")
	stopOnError, _ := cmd.Flags().GetBool("stop-on-error")

	state := shell.NewState()

	// Batch mode: -c flag
	if batchCmd != "" {
		commands, err := shell.SplitCommands(batchCmd)
		if err != nil {
			return fmt.Errorf("parse error: %w", err)
		}
		return runBatch(commands, state, stopOnError)
	}

	// Batch mode: --script flag
	if scriptFile != "" {
		raw, err := os.ReadFile(scriptFile)
		if err != nil {
			return err
		}
		commands, err := shell.SplitCommands(string(raw))
		if err != nil {
			return fmt.Errorf("parse error in %s: %w", scriptFile, err)
		}
		return runBatch(commands, state, stopOnError)
	}

	// Batch mode: piped stdin (not a terminal)
	if !isTerminal(os.Stdin) {
		return runStdinBatch(os.Stdin, state, stopOnError)
	}

	// Interactive mode
	return runInteractive(state)
}

// verifyShellAccess checks that the active profile has a URL and an API key.
// The shell does not refuse on capabilities.shell on its own: the install's
// licence gate answers each command (a 402 with the licence category, exit 6
// and the hint on what a free licence needs), which says more than the
// shell's old "contact support to enable shell access" did.
func verifyShellAccess() error {
	if _, err := api.NewFromConfig(); err != nil {
		return withHint(fmt.Errorf("shell requires a configured API key: %w", err), "Run `p202 config set-url <url>` and `p202 config set-key <key>` first.")
	}
	return nil
}

func isTerminal(f *os.File) bool {
	fi, err := f.Stat()
	if err != nil {
		return false
	}
	return (fi.Mode() & os.ModeCharDevice) != 0
}

// runInteractive runs the REPL loop with a prompt, reading from stdin line by line.
func runInteractive(state *shell.State) error {
	scanner := bufio.NewScanner(os.Stdin)
	// Allow long pasted lines; the default 64K token limit is easy to hit.
	scanner.Buffer(make([]byte, 0, 64*1024), 10*1024*1024)
	activeProfile := currentProfileName()

	fmt.Println("p202 interactive shell. Type 'help' for commands, 'exit' to quit.")
	for {
		fmt.Printf("[%s]> ", activeProfile)
		if !scanner.Scan() {
			fmt.Println()
			break
		}
		line := strings.TrimSpace(scanner.Text())
		if line == "" {
			continue
		}

		// Handle built-in commands
		if handled, newProfile, exit, err := handleBuiltin(line, state, activeProfile); handled {
			if err != nil {
				fmt.Fprintf(os.Stderr, "Error: %v\n", err)
				continue
			}
			if exit {
				return nil
			}
			if newProfile != "" {
				activeProfile = newProfile
			}
			continue
		}

		// Execute as p202 command
		output, err := executeShellCommand(line)
		if err != nil {
			printOutput(output) // partial output produced before the error
			fmt.Fprintf(os.Stderr, "Error: %v\n", err)
			continue
		}
		storeResult(state, output)
		printOutput(output)
	}
	return scanner.Err()
}

// runBatch executes a list of commands sequentially. Shell built-ins
// (use, vars, $name = ..., exit, ...) work the same as in interactive mode.
// If jsonOutput is set, emits JSONL (one JSON object per command). Returns
// an error if any command fails and stopOnError is true.
func runBatch(commands []string, state *shell.State, stopOnError bool) error {
	if err := refuseExecScriptProfileChange(commands); err != nil {
		return err
	}
	var failures []error // every failed command's error, built-ins included
	activeProfile := currentProfileName()
	ran := 0 // commands that ran before the current one, built-ins included
	for i, cmdStr := range commands {
		cmdStr = strings.TrimSpace(cmdStr)
		if cmdStr == "" {
			continue
		}

		var handled, exit bool
		var newProfile string
		var builtinErr error
		if jsonOutput {
			// Capture built-in output so it doesn't corrupt the JSONL stream.
			builtinOut := captureStdout(func() {
				handled, newProfile, exit, builtinErr = handleBuiltin(cmdStr, state, activeProfile)
			})
			if handled {
				emitBatchResult(cmdStr, builtinOut, builtinErr)
			}
		} else {
			handled, newProfile, exit, builtinErr = handleBuiltin(cmdStr, state, activeProfile)
		}
		if handled {
			if builtinErr != nil {
				failures = append(failures, builtinErr)
				if !jsonOutput {
					fmt.Fprintf(os.Stderr, "Error [%s]: %v\n", cmdStr, builtinErr)
				}
				if stopOnError || api.IsTargetRefusal(builtinErr) {
					return batchStopped(fmt.Errorf("stopped on error: %w", builtinErr), builtinErr, commands[i:], ran)
				}
			}
			if exit {
				break
			}
			if newProfile != "" {
				activeProfile = newProfile
			}
			ran++
			continue
		}

		output, err := executeShellCommand(cmdStr)
		if err != nil {
			failures = append(failures, err)
			if jsonOutput {
				emitBatchResult(cmdStr, output, err)
			} else {
				printOutput(output) // partial output produced before the error
				fmt.Fprintf(os.Stderr, "Error [%s]: %v\n", cmdStr, err)
			}
			if stopOnError || api.IsTargetRefusal(err) {
				return batchStopped(fmt.Errorf("stopped on error: %w", err), err, commands[i:], ran)
			}
			continue
		}

		if jsonOutput {
			emitBatchResult(cmdStr, output, nil)
		} else {
			printOutput(output)
		}
		storeResult(state, output)
		ran++
	}

	if len(failures) > 0 {
		if refused := licenceRefusal(failures...); refused != nil {
			// Every failed command met the install's 402: say so with the
			// licence category, exit 6 and the licence hint, not a generic failure.
			return fmt.Errorf("one or more commands failed: %w", refused)
		}
		if limited := rateLimited(failures...); limited != nil {
			// Every failed command met a 429: keep its category and exit 7, but
			// not its "run the same command again": the batch's other commands ran.
			wait := 0
			for _, f := range failures {
				var apiErr *api.APIError
				if errors.As(f, &apiErr) && apiErr.RetryAfter > wait {
					wait = apiErr.RetryAfter
				}
			}
			waitFor := "a minute"
			if wait > 0 {
				waitFor = fmt.Sprintf("%d seconds", wait)
			}
			return withHint(fmt.Errorf("one or more commands failed: %w", limited),
				"Every failed command was rate limited; nothing in them is wrong. Wait %s, then run only the commands that failed again: the others already ran.", waitFor)
		}
		return fmt.Errorf("one or more commands failed")
	}
	return nil
}

// runStdinBatch reads commands from a reader (one per line, or semicolon-separated).
func runStdinBatch(r io.Reader, state *shell.State, stopOnError bool) error {
	raw, err := io.ReadAll(r)
	if err != nil {
		return fmt.Errorf("failed to read stdin: %w", err)
	}
	commands, err := shell.SplitCommands(string(raw))
	if err != nil {
		return fmt.Errorf("parse error: %w", err)
	}
	return runBatch(commands, state, stopOnError)
}

// emitBatchResult writes a single JSONL line for batch output. Partial
// output produced before an error is included alongside the error.
func emitBatchResult(command string, output []byte, err error) {
	result := map[string]interface{}{
		"command": command,
		"success": err == nil,
	}
	if err != nil {
		result["error"] = err.Error()
	}
	if len(output) > 0 {
		var parsed interface{}
		if json.Unmarshal(output, &parsed) == nil {
			result["data"] = parsed
		} else {
			result["output"] = strings.TrimSpace(string(output))
		}
	}
	line, marshalErr := json.Marshal(result)
	if marshalErr != nil {
		// Never drop a batch record silently: a consumer counting JSONL lines
		// against commands would misread the run as having fewer results.
		fmt.Fprintf(os.Stderr, "Error encoding result for %q: %v\n", command, marshalErr)
		fmt.Printf("{\"command\":%q,\"success\":false,\"error\":\"result could not be encoded\"}\n", command)
		return
	}
	fmt.Println(string(line))
}

// handleBuiltin checks for shell-specific commands that are not Cobra subcommands.
// Returns (handled, newProfileName, exit, err). newProfileName is non-empty only
// if the profile changed; exit is true when the session should end. Errors are
// returned rather than printed so callers can fail batches and honor
// --stop-on-error the same way as for regular commands.
func handleBuiltin(line string, state *shell.State, currentProfile string) (bool, string, bool, error) {
	lower := strings.ToLower(strings.TrimSpace(line))

	switch {
	case lower == "exit" || lower == "quit":
		// Signal the caller to stop instead of os.Exit, so deferred cleanup runs.
		return true, "", true, nil

	case lower == "help":
		printShellHelp()
		return true, "", false, nil

	case lower == "vars":
		fmt.Print(state.FormatVarsList())
		return true, "", false, nil

	case strings.HasPrefix(lower, "unset "):
		name := strings.TrimSpace(line[6:])
		name = strings.TrimPrefix(name, "$")
		if name == "" {
			return true, "", false, fmt.Errorf("usage: unset <variable>")
		}
		if !state.Delete(name) {
			return true, "", false, fmt.Errorf("variable $%s not found", name)
		}
		fmt.Printf("Deleted $%s\n", name)
		return true, "", false, nil

	case lower == "use":
		fmt.Printf("Active profile: %s\n", currentProfile)
		return true, "", false, nil

	case strings.HasPrefix(lower, "use "):
		newName := strings.TrimSpace(line[4:])
		newProfile, err := switchProfile(newName)
		if err != nil {
			return true, "", false, err
		}
		fmt.Printf("Switched to profile: %s\n", newProfile)
		return true, newProfile, false, nil

	case strings.HasPrefix(lower, "history"):
		fmt.Println("Command history is available via terminal line editing (up/down arrows).")
		return true, "", false, nil
	}

	// Check for variable assignment: $name = command...
	if strings.HasPrefix(line, "$") {
		if eqIdx := strings.Index(line, "="); eqIdx >= 0 {
			varName := strings.TrimSpace(line[1:eqIdx])
			cmdStr := strings.TrimSpace(line[eqIdx+1:])
			if varName == "" || strings.ContainsAny(varName, " \t") {
				return true, "", false, fmt.Errorf("syntax error: expected $name = command")
			}
			if cmdStr == "" {
				return true, "", false, fmt.Errorf("syntax error: assignment to $%s requires a command", varName)
			}
			output, err := executeShellCommandWith(cmdStr, true)
			if err != nil {
				printOutput(output) // partial output produced before the error
				return true, "", false, err
			}
			value, ok := normalizeValue(output)
			if !ok {
				// Captured as JSON above, so empty stdout is unambiguous here: a
				// void operation (delete, revoke) that reports success on stderr
				// and has no result to store. An empty result SET is {"data":[]}
				// and lands in state.Set below. Silently leaving $name unset
				// would let the user believe the result was captured.
				return true, "", false, fmt.Errorf("command produced no output to capture; $%s was not set", varName)
			}
			state.Set(varName, value)
			printOutput(output)
			return true, "", false, nil
		}

		// Variable reference: $name (just print it)
		varName := strings.TrimSpace(line[1:])
		if varName != "" && !strings.Contains(varName, " ") {
			val, ok := state.Get(varName)
			if !ok {
				return true, "", false, fmt.Errorf("variable $%s not found", varName)
			}
			var parsed interface{}
			if json.Unmarshal(val, &parsed) == nil {
				pretty, err := json.MarshalIndent(parsed, "", "  ")
				if err == nil {
					fmt.Println(string(pretty))
					return true, "", false, nil
				}
			}
			fmt.Println(string(val))
			return true, "", false, nil
		}
	}

	return false, "", false, nil
}

func printShellHelp() {
	fmt.Print(`Shell commands:
  help                Show this help
  use [profile]       Show or switch the active profile
  vars                List stored variables
  unset $name         Delete a stored variable
  $name = command     Run command and store result in $name
  $name               Print stored variable
  exit / quit         Exit the shell

All p202 commands work directly (without the p202 prefix):
  campaign list       List campaigns
  report summary      Run a summary report
  config show         Show current config
  ...

Batch mode (for AI agents):
  p202 shell -c "cmd1; cmd2; cmd3"
  echo "cmd1\ncmd2" | p202 shell
  p202 shell --script file.txt
`)
}

// switchProfile validates and activates a profile for the current shell session.
// This uses the in-memory override, not persisted config.
func switchProfile(name string) (string, error) {
	name = strings.TrimSpace(name)
	if name == "" {
		return "", validationError("profile name is required")
	}
	if err := refuseExecProfileChange(name, ""); err != nil {
		return "", err
	}

	cfg, err := configpkg.Load()
	if err != nil {
		return "", err
	}
	if _, exists := cfg.Profiles[name]; !exists {
		return "", validationError("profile %q not found. available: %s", name, strings.Join(cfg.ProfileNames(), ", "))
	}

	// The profile switched to must be configured, as at shell startup.
	previous := configpkg.GetActiveOverride()
	configpkg.SetActiveOverride(name)
	if err := verifyShellAccess(); err != nil {
		configpkg.SetActiveOverride(previous)
		return "", fmt.Errorf("cannot switch to profile %q: %w", name, err)
	}
	return name, nil
}

// currentProfileName returns the name of the currently active profile.
func currentProfileName() string {
	_, name, err := configpkg.LoadProfileWithName("")
	if err != nil {
		return "default"
	}
	return name
}

// executeShellCommand parses a command line and dispatches it through the
// Cobra command tree, capturing stdout output. On error, any partial output
// produced before the failure is returned alongside the error; the caller
// decides how to surface it (printing it here would corrupt JSONL output).
func executeShellCommand(line string) ([]byte, error) {
	return executeShellCommandWith(line, false)
}

// executeShellCommandWith runs a shell line, optionally forcing JSON output.
//
// forceJSON exists for `$name = <command>`. In the session's default table
// mode a list with zero rows writes NOTHING to stdout — renderTable sends
// "No results." to stderr — so an empty capture is indistinguishable from a
// void operation that has no result at all. Forcing JSON removes the
// ambiguity at the source rather than making the assignment guess: an empty
// result set becomes {"data":[]} and is stored, while a genuine void
// operation still writes nothing and is reported. Variables hold JSON
// anyway ($name pretty-prints the stored value), so this is also the format
// the capture is for.
func executeShellCommandWith(line string, forceJSON bool) ([]byte, error) {
	tokens, err := shell.TokenizeLine(line)
	if err != nil {
		return nil, fmt.Errorf("parse error: %w", err)
	}
	if len(tokens) == 0 {
		return nil, nil
	}

	// Prevent recursive shell invocation
	if tokens[0] == "shell" {
		return nil, validationError("cannot run shell from within shell")
	}

	// Save session-level state. Cobra retains parsed flag values and their
	// Changed markers between Execute() calls, so a --force or --limit from
	// an earlier shell command would silently apply to later ones. Reset the
	// whole tree to defaults, then re-apply the session's persistent flags.
	savedJSON := jsonOutput
	savedCSV := csvOutput
	savedTable := tableOutput
	savedCompact, savedSource, savedImplicit := compactJSON, outputSource, outputImplicit
	savedProfile := profileName
	savedGroup := groupName
	// --staged is a safety promise, not a display preference: losing it in
	// the reset would make `p202 shell --staged` execute the writes it said
	// it would only propose. PersistentPreRunE reads this variable on every
	// Execute(), so it has to be restored like the others.
	savedStaged := stagedWrites
	savedTarget, outer, savedMCP := taskTarget, sessionTarget, mcpToolRun
	if savedTarget != "" {
		sessionTarget = savedTarget
	}
	// The command path the top-level error envelope and its hint name.
	// PersistentPreRunE re-stamps this for every inner command, so without
	// restoring it a failing `p202 shell` reports the LAST command the batch
	// ran and points an agent at that command's --help instead of its own.
	savedCommandPath := activeCommandPath
	sessionOverride := configpkg.GetActiveOverride()

	resetAllFlags(rootCmd)
	// A format the session did not ask for by flag (agent, P202_OUTPUT,
	// config) is derived again per command, so that command's --table wins.
	if !savedImplicit {
		jsonOutput = savedJSON
		csvOutput = savedCSV
		tableOutput = savedTable
	}
	// A capture is JSON whatever the session's format: set here, before
	// Execute(), it reads to resolveOutputMode as an explicit --json, so
	// neither P202_OUTPUT, config nor agent detection re-derives it. The
	// other formats are cleared, or a --csv session would make every
	// capture a "--json and --csv" conflict.
	if forceJSON {
		jsonOutput, csvOutput, tableOutput = true, false, false
	}
	profileName = savedProfile
	groupName = savedGroup
	stagedWrites = savedStaged
	// PersistentPreRunE sets the active override from the --profile flag,
	// which would clobber "use <profile>". Route the session's profile
	// through the flag variable so the executed command actually uses it.
	if sessionOverride != "" {
		profileName = sessionOverride
	}

	rootCmd.SetArgs(tokens)

	var cmdErr error
	api.ForgetLastAnswer()
	captured := captureStdout(func() {
		if cmdErr = flagAliasConflict(rootCmd, tokens); cmdErr == nil {
			cmdErr = rootCmd.Execute()
		}
	})

	// Restore session-level state the command's own flags may have modified.
	activeCommandPath = savedCommandPath
	jsonOutput = savedJSON
	csvOutput = savedCSV
	tableOutput = savedTable
	compactJSON, outputSource, outputImplicit = savedCompact, savedSource, savedImplicit
	profileName = savedProfile
	groupName = savedGroup
	stagedWrites = savedStaged
	api.SetStagedMode(savedStaged)
	taskTarget, sessionTarget, mcpToolRun = savedTarget, outer, savedMCP
	_ = configureTaskTarget()
	configpkg.SetActiveOverride(sessionOverride)

	if cmdErr != nil {
		return captured, cmdErr
	}
	return captured, nil
}

// captureStdout runs fn with os.Stdout redirected to a pipe and returns what
// was written. The pipe is drained concurrently so writers never block on the
// kernel pipe buffer (~64KB), which would deadlock on large command output.
func captureStdout(fn func()) []byte {
	r, w, err := os.Pipe()
	if err != nil {
		// Can't capture; run uncaptured rather than fail the command.
		fn()
		return nil
	}

	oldStdout := os.Stdout
	os.Stdout = w

	done := make(chan []byte, 1)
	go func() {
		buf, _ := io.ReadAll(r)
		done <- buf
	}()

	// Restore through a defer: if fn panics, leaving os.Stdout pointing at this
	// pipe would silence every later command in the session and leak the reader
	// goroutine. The panic still propagates after the restore runs.
	var captured []byte
	func() {
		defer func() {
			os.Stdout = oldStdout
			_ = w.Close()
			captured = <-done
			_ = r.Close()
		}()
		fn()
	}()
	return captured
}

// printOutput writes command output to stdout, ensuring a trailing newline.
func printOutput(output []byte) {
	if len(output) == 0 {
		return
	}
	fmt.Print(string(output))
	if output[len(output)-1] != '\n' {
		fmt.Println()
	}
}

// normalizeValue converts command output into a JSON value for session
// variables: JSON output is stored as-is, anything else as a JSON string.
// Returns false for empty output.
func normalizeValue(output []byte) (json.RawMessage, bool) {
	trimmed := bytes.TrimSpace(output)
	if len(trimmed) == 0 {
		return nil, false
	}
	if json.Valid(trimmed) {
		return json.RawMessage(trimmed), true
	}
	quoted, err := json.Marshal(string(trimmed))
	if err != nil {
		return nil, false
	}
	return json.RawMessage(quoted), true
}

// storeResult saves command output as the $_ variable. A command that produced
// no output sets $_ to null rather than leaving the previous command's value in
// place, which would misreport stale data as the last result.
func storeResult(state *shell.State, output []byte) {
	if value, ok := normalizeValue(output); ok {
		state.SetLast(value)
		return
	}
	state.SetLast(json.RawMessage("null"))
}

func init() {
	shellCmd.Flags().StringP("command", "c", "", "Execute commands and exit (semicolon-separated)")
	shellCmd.Flags().String("script", "", "Read and execute commands from a file")
	shellCmd.Flags().Bool("stop-on-error", false, "Stop batch execution on first error")
	rootCmd.AddCommand(shellCmd)
}

// batchStopped is the error of a --stop-on-error batch stopped at the first
// of rest after ran commands already ran: the failed command's own step,
// then to run only it and the commands after it. Its own hint ("run the
// same command again" for a 429) is right for the command and wrong for the
// batch, whose earlier commands would run a second time (CLAUDE.md #13).
func batchStopped(stopped, err error, rest []string, ran int) error {
	if api.IsTargetRefusal(err) {
		return fmt.Errorf("%d earlier command(s) completed, later commands not attempted: %w", ran, stopped)
	}
	if ran == 0 {
		return stopped
	}
	left := make([]string, 0, len(rest))
	for _, c := range rest {
		if c = strings.TrimSpace(c); c != "" {
			left = append(left, c)
		}
	}
	listed := strings.Join(left, "; ")
	if len(left) > 5 {
		listed = strings.Join(left[:5], "; ") + fmt.Sprintf("; and %d more", len(left)-5)
	}
	resume := fmt.Sprintf("The %d command(s) before it already ran: then run only the failed command and the ones after it (`%s`), "+
		"not the whole batch, which would run those a second time.", ran, listed)
	var apiErr *api.APIError
	if errors.As(err, &apiErr) && apiErr.Status == http.StatusTooManyRequests {
		wait := "a minute"
		if apiErr.RetryAfter > 0 {
			wait = fmt.Sprintf("%d seconds (the server's Retry-After)", apiErr.RetryAfter)
		}
		return withHint(stopped, "Rate limited; nothing in the command is wrong. Wait %s. %s", wait, resume)
	}
	if first := strings.TrimSpace(rawHintFor(err)); first != "" {
		return withHint(stopped, "%s %s", first, resume)
	}
	return withHint(stopped, "Fix what the message names. %s", resume)
}
