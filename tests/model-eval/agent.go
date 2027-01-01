package main

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"os"
	"os/exec"
	"regexp"
	"strings"
	"time"
	"unicode/utf8"
)

const (
	callTimeout = 30 * time.Second
	// What an agent program commonly shows its model of one command's output.
	maxCallOutput = 30000
	// Keeps a conversation below the length where providers charge more.
	maxAllOutput = 200000

	agentFailed = "p202-model-agent"
)

// agentFailure finds the outcome in what the runner reports of a failed agent.
var agentFailure = regexp.MustCompile(agentFailed + ` ([a-z_]+): (.*)`)

// runAgent is the agent process `p202 eval run` starts for one attempt: the
// prompt on stdin, the model's reply on stdout. It has no key and one thing
// it can do, which is to run the p202 on its PATH with a list of arguments.
func runAgent(socket string, stdin io.Reader, stdout, stderr io.Writer) int {
	fail := func(outcome, why string) int {
		fmt.Fprintf(stderr, "%s %s: %s\n", agentFailed, outcome, strings.ReplaceAll(why, "\n", " "))
		return 1
	}
	prompt, err := io.ReadAll(stdin)
	if err != nil {
		return fail(outcomeCrash, "reading the prompt: "+err.Error())
	}
	bin, err := exec.LookPath("p202")
	if err != nil {
		return fail(outcomeCrash, "no p202 on the PATH: "+err.Error())
	}
	client := &http.Client{Transport: &http.Transport{DialContext: func(ctx context.Context, _, _ string) (net.Conn, error) {
		return (&net.Dialer{}).DialContext(ctx, "unix", socket)
	}}}
	action, err := askBroker(client, "/start", startRequest{Prompt: string(prompt)})
	printed := 0
	for err == nil && len(action.Calls) > 0 {
		results := make([]ToolResult, 0, len(action.Calls))
		for _, call := range action.Calls {
			if call.Problem != "" {
				results = append(results, ToolResult{ID: call.ID, Output: "Error: " + call.Problem, IsError: true})
				continue
			}
			result := runP202(bin, call, maxAllOutput-printed)
			printed += len(result.Output)
			results = append(results, result)
		}
		action, err = askBroker(client, "/resume", resumeRequest{Session: action.Session, Results: results})
	}
	if err != nil {
		return fail(outcomeCrash, err.Error())
	}
	if action.Outcome != "" {
		return fail(action.Outcome, action.Why)
	}
	if _, err := io.WriteString(stdout, action.Text+"\n"); err != nil {
		return fail(outcomeCrash, "printing the reply: "+err.Error())
	}
	return 0
}

func askBroker(client *http.Client, path string, body any) (Action, error) {
	raw, err := json.Marshal(body)
	if err != nil {
		return Action{}, fmt.Errorf("encoding the request: %w", err)
	}
	resp, err := client.Post("http://broker"+path, "application/json", bytes.NewReader(raw))
	if err != nil {
		return Action{}, fmt.Errorf("asking for the next step: %w", err)
	}
	defer resp.Body.Close()
	answer, err := io.ReadAll(resp.Body)
	if err != nil {
		return Action{}, fmt.Errorf("reading the next step: %w", err)
	}
	if resp.StatusCode != http.StatusOK {
		return Action{}, fmt.Errorf("asking for the next step: HTTP %d: %s", resp.StatusCode, strings.TrimSpace(string(answer)))
	}
	var a Action
	if err := json.Unmarshal(answer, &a); err != nil {
		return Action{}, fmt.Errorf("reading the next step: %w", err)
	}
	return a, nil
}

// p202Env is all of the environment the command gets.
func p202Env() []string {
	env := []string{}
	for _, name := range []string{"PATH", "HOME", "LANG", "TMPDIR", "PWD"} {
		if v, ok := os.LookupEnv(name); ok {
			env = append(env, name+"="+v)
		}
	}
	return env
}

func runP202(bin string, call ToolCall, room int) ToolResult {
	ctx, cancel := context.WithTimeout(context.Background(), callTimeout)
	defer cancel()
	cmd := exec.CommandContext(ctx, bin, call.Args...)
	cmd.Env = p202Env()
	cmd.WaitDelay = time.Second
	out := &cutBuffer{limit: min(maxCallOutput, max(room, 0))}
	cmd.Stdout, cmd.Stderr = out, out
	err := cmd.Run()
	var exit *exec.ExitError
	switch {
	case ctx.Err() != nil:
		return ToolResult{ID: call.ID, Output: fmt.Sprintf("Error: p202 did not end within %s", callTimeout), IsError: true}
	case err != nil && !errors.As(err, &exit):
		return ToolResult{ID: call.ID, Output: "Error: p202 could not be started", IsError: true}
	}
	text := fmt.Sprintf("exit status %d\n%s", cmd.ProcessState.ExitCode(), strings.ToValidUTF8(out.buf.String(), "?"))
	if out.cut > 0 {
		text += fmt.Sprintf("\n[cut: %d more bytes]", out.cut)
	}
	return ToolResult{ID: call.ID, Output: text, IsError: cmd.ProcessState.ExitCode() != 0}
}

// cutBuffer keeps the first limit bytes, whole characters, and counts the rest.
type cutBuffer struct {
	buf   bytes.Buffer
	limit int
	cut   int
}

func (b *cutBuffer) Write(p []byte) (int, error) {
	keep := min(len(p), max(b.limit-b.buf.Len(), 0))
	if b.cut > 0 {
		keep = 0
	}
	for keep > 0 && keep < len(p) && !utf8.RuneStart(p[keep]) {
		keep--
	}
	b.buf.Write(p[:keep])
	b.cut += len(p) - keep
	return len(p), nil
}
