//go:build !js

package cmd

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	osexec "os/exec"
	"regexp"
	"strings"
	"sync"
	"time"
	"unicode/utf8"

	"p202/internal/api"
	configpkg "p202/internal/config"

	"github.com/modelcontextprotocol/go-sdk/mcp"
	"github.com/spf13/cobra"
)

// mcpCallTimeout bounds one tool call; Claude gives up on a call after 240 s.
const mcpCallTimeout = 200 * time.Second

// mcpCallResult is what running one tool call produced.
type mcpCallResult struct {
	ExitCode int
	Stdout   []byte
	Stderr   []byte
}

// mcpToolRunner runs one tool call. The server runs each call as a child
// process, `p202 mcp call <tool> --input -` with the arguments on its
// stdin: the CLI keeps output modes and the staged flag in process globals,
// so two calls cannot share a process, and stdout here is the protocol
// channel.
var mcpToolRunner = runMCPChild

func init() {
	mcpCmd.RunE = func(cmd *cobra.Command, args []string) error {
		policy, err := newMCPServerPolicy(mcpReadOnly, api.StagedMode(), profileName)
		if err != nil {
			return err
		}
		// Anything that writes to stdout from here on would corrupt the
		// protocol: the transport keeps the real stdout, and the rest of the
		// process writes to stderr.
		protocolOut := os.Stdout
		os.Stdout = os.Stderr
		defer func() { os.Stdout = protocolOut }()
		server, err := newMCPServer(policy)
		if err != nil {
			return err
		}
		return server.Run(cmd.Context(), &mcp.IOTransport{Reader: os.Stdin, Writer: nopWriteCloser{protocolOut}})
	}
}

type nopWriteCloser struct{ io.Writer }

func (nopWriteCloser) Close() error { return nil }

// mcpServerPolicy is what the server was started with; every call's child
// gets it again, because a child inherits no flags (CLAUDE.md #14).
type mcpServerPolicy struct {
	readOnly bool
	staged   bool
	profile  string
	target   string
}

// newMCPServerPolicy pins the profile when the server starts. Left to each
// call, the config's active profile would decide, so `p202 config use
// other` in another terminal would move a running AI session to another
// install without a word.
func newMCPServerPolicy(readOnly, staged bool, profile string) (mcpServerPolicy, error) {
	if err := refuseEnvForPinnedProfile(profile, "The MCP server"); err != nil {
		return mcpServerPolicy{}, err
	}
	_, name, err := configpkg.LoadProfileWithName(profile)
	if err != nil {
		return mcpServerPolicy{}, withHint(fmt.Errorf("the MCP server needs an install to talk to: %w", err),
			"Set one up with `p202 config set-url <install address>` and `p202 config set-key <API key>`, or pass --profile.")
	}
	if name == "" {
		return mcpServerPolicy{}, validationError("the MCP server needs a named profile, and none is active").
			WithHint("`p202 config list-profiles` lists them; pass --profile <name>.")
	}
	target, _ := api.TaskBinding()
	return mcpServerPolicy{readOnly: readOnly, staged: staged, profile: name, target: target}, nil
}

func (p mcpServerPolicy) childArgs(tool string) []string {
	args := []string{"--profile=" + p.profile}
	if p.target != "" {
		args = append(args, "--task-target="+p.target)
	}
	if p.staged {
		args = append(args, "--staged")
	}
	args = append(args, "mcp", "call", tool, "--input=-")
	if p.readOnly {
		args = append(args, "--read-only")
	}
	return args
}

func newMCPServer(policy mcpServerPolicy) (*mcp.Server, error) {
	cat, err := buildMCPCatalog(rootCmd, policy.readOnly, policy.staged)
	if err != nil {
		return nil, err
	}
	version := rootCmd.Version
	if version == "" {
		version = "dev"
	}
	deferred, err := buildMCPDeferredTools(rootCmd, policy.readOnly, policy.staged)
	if err != nil {
		return nil, err
	}
	instructions := cat.Instructions
	if len(deferred) > 0 {
		instructions += mcpMoreToolsInstructions
	}
	// The tool list changes when get_more_tools loads one: say so
	// (notifications/tools/list_changed). With nothing to load it never changes.
	server := mcp.NewServer(&mcp.Implementation{Name: "prosper202", Title: "Prosper202", Version: version},
		&mcp.ServerOptions{Instructions: instructions, Capabilities: &mcp.ServerCapabilities{Tools: &mcp.ToolCapabilities{ListChanged: len(deferred) > 0}}})
	for _, t := range cat.Tools {
		server.AddTool(mcpSDKTool(t), mcpToolHandler(policy, t))
	}
	var loader *mcpDeferredLoader
	if len(deferred) > 0 {
		// Build before accepting concurrent calls. Cobra populates flag sets
		// while describing a command and cannot be walked by several handlers.
		loader = &mcpDeferredLoader{
			server: server, policy: policy, tools: deferred, loaded: map[string]bool{},
			tree: buildCommandTree(rootCmd),
		}
		server.AddTool(mcpGetMoreToolsTool(), loader.getMoreTools)
	}
	// A call by a renamed tool's older name runs the current tool; a call to
	// a deferred tool never loaded is loaded first and then run.
	server.AddReceivingMiddleware(func(next mcp.MethodHandler) mcp.MethodHandler {
		return func(ctx context.Context, method string, req mcp.Request) (mcp.Result, error) {
			if call, ok := req.(*mcp.CallToolRequest); ok && method == "tools/call" && call.Params != nil {
				call.Params.Name = mcpCurrentToolName(call.Params.Name)
				if loader != nil {
					loader.load(call.Params.Name)
				}
			}
			return next(ctx, method, req)
		}
	})
	return server, nil
}

// mcpMoreToolsInstructions tells the model the list is not every tool.
const mcpMoreToolsInstructions = " Not every tool is listed: when none fits what the user asked, call get_more_tools with the task."

func mcpSDKTool(t mcpTool) *mcp.Tool {
	destructive, openWorld := t.Annotations.DestructiveHint, t.Annotations.OpenWorldHint
	return &mcp.Tool{
		Name:        t.Name,
		Title:       t.Title,
		Description: t.Description,
		InputSchema: t.InputSchema,
		Annotations: &mcp.ToolAnnotations{
			Title:           t.Annotations.Title,
			ReadOnlyHint:    t.Annotations.ReadOnlyHint,
			DestructiveHint: &destructive,
			IdempotentHint:  t.Annotations.IdempotentHint,
			OpenWorldHint:   &openWorld,
		},
	}
}

// mcpToolHandler runs one call of the tool as a child process.
func mcpToolHandler(policy mcpServerPolicy, t mcpTool) mcp.ToolHandler {
	name, readOnly := t.Name, t.Annotations.ReadOnlyHint
	return func(ctx context.Context, req *mcp.CallToolRequest) (*mcp.CallToolResult, error) {
		input := []byte(req.Params.Arguments)
		if len(bytes.TrimSpace(input)) == 0 {
			input = []byte("{}")
		}
		ctx, cancel := context.WithTimeout(ctx, mcpCallTimeout)
		defer cancel()
		// Made here, so a call stopped before it could answer has one too.
		id := api.NewRequestID()
		res, err := mcpToolRunner(ctx, policy.childArgs(name), input, id)
		result := mcpShapeResult(res, readOnly, policy.staged || mcpMayPropose(name))
		if err != nil {
			result = mcpRunFailure(name, readOnly, id, err)
		}
		result.Meta = mcp.Meta{mcpRequestIDMeta: id}
		return result, nil
	}
}

// mcpGetMoreToolsTool is marked a read: it changes no data, only which tools
// this session lists, and a tool it loads keeps its own annotations (a
// write is still approved as a write when it is called).
func mcpGetMoreToolsTool() *mcp.Tool {
	no := false
	return &mcp.Tool{
		Name:  mcpGetMoreTools,
		Title: "More tools for a task",
		Description: "When no listed tool fits what the user asked, send the task in a few words: the matching tools join the list, " +
			"named here with what each does and takes, to call as any other tool.",
		InputSchema: mcpSchema{Type: "object", Required: []string{"task"}, Properties: map[string]mcpProperty{
			"task": {Type: "string", Description: "What the user asked, e.g. \"why did a conversion not reach Google Ads\"."},
		}},
		Annotations: &mcp.ToolAnnotations{Title: "More tools for a task", ReadOnlyHint: true, DestructiveHint: &no, IdempotentHint: true, OpenWorldHint: &no},
	}
}

// mcpDeferredLoader adds deferred tools to the server as they are asked for.
type mcpDeferredLoader struct {
	tree   commandTree
	server *mcp.Server
	policy mcpServerPolicy
	tools  []mcpTool
	mu     sync.Mutex
	loaded map[string]bool
}

// load adds the named deferred tool once; a name that is no deferred tool
// is left to the server, which answers it as unknown.
func (l *mcpDeferredLoader) load(name string) bool {
	l.mu.Lock()
	defer l.mu.Unlock()
	if l.loaded[name] {
		return true
	}
	for _, t := range l.tools {
		if t.Name == name {
			l.server.AddTool(mcpSDKTool(t), mcpToolHandler(l.policy, t))
			l.loaded[name] = true
			return true
		}
	}
	return false
}

func (l *mcpDeferredLoader) getMoreTools(ctx context.Context, req *mcp.CallToolRequest) (*mcp.CallToolResult, error) {
	var args struct {
		Task *string `json:"task"`
	}
	raw := bytes.TrimSpace([]byte(req.Params.Arguments))
	if len(raw) == 0 {
		raw = []byte("{}")
	}
	fields, err := mcpDecodeObject(raw)
	if err == nil {
		for k := range fields {
			if k != "task" {
				err = fmt.Errorf("%s is not an argument of %s", k, mcpGetMoreTools)
			}
		}
	}
	if err == nil {
		err = json.Unmarshal(raw, &args)
	}
	if err != nil || args.Task == nil || strings.TrimSpace(*args.Task) == "" {
		message := "get_more_tools needs task: what the user asked, as text"
		if err != nil {
			message = "get_more_tools could not read its arguments: " + err.Error()
		}
		return mcpErrorResult(message, "validation", `Send {"task": "<what the user asked>"}.`), nil
	}
	ask := askOf(*args.Task, intentUnstated)
	matched := mcpOrderByEffect(mcpMatchDeferred(*args.Task, mcpDeferredToolSpecs, l.tools), ask)
	// The arguments too: a client that ignores list_changed never sees the
	// tool's listing, and would learn what it needs only from a refusal.
	type found struct {
		Name        string        `json:"name"`
		Description string        `json:"description"`
		Effect      commandEffect `json:"effect"`
		InputSchema mcpSchema     `json:"input_schema"`
	}
	out := struct {
		Intent searchIntent `json:"intent"`
		Tools  []found      `json:"tools"`
		// CLI are the commands no tool runs that `p202 search` puts first
		// for the task.
		CLI  []mcpCLICommand `json:"cli,omitempty"`
		Note string          `json:"note"`
	}{Intent: ask.intent, Tools: []found{}, CLI: mcpCLIOnly(l.tree, *args.Task)}
	for _, t := range matched {
		l.load(t.Name)
		out.Tools = append(out.Tools, found{t.Name, mcpOneLine(t), mcpToolEffect(t.Name), t.InputSchema})
	}
	if len(matched) == 0 {
		names := make([]string, 0, len(l.tools))
		for _, t := range l.tools {
			names = append(names, t.Name+" ("+t.Title+")")
		}
		out.Note = "No more tools match that task. The ones that can be added are: " + strings.Join(names, "; ") +
			". Ask again with words of one of them, or use the listed tools."
	} else {
		out.Note = "These tools are now in the list; call them by name. effect says whether one only reads, writes, or is destructive."
	}
	if len(out.CLI) > 0 {
		out.Note += " No tool runs the commands under cli, which `p202 search` ranks first for this task: they run in a terminal."
	}
	body, err := json.Marshal(out)
	if err != nil {
		return nil, fmt.Errorf("encoding the matching tools: %w", err)
	}
	return &mcp.CallToolResult{Content: []mcp.Content{&mcp.TextContent{Text: string(body)}}}, nil
}

var (
	errMCPTimedOut  = fmt.Errorf("it ran past %s and was stopped", mcpCallTimeout)
	errMCPCancelled = errors.New("the AI app cancelled it")
)

// mcpRequestIDMeta names the call's request id in a result, for the client;
// the hosted server answers it under the same name.
const mcpRequestIDMeta = "com.tracking202/request_id"

func runMCPChild(ctx context.Context, args []string, input []byte, requestID string) (mcpCallResult, error) {
	exe, err := os.Executable()
	if err != nil {
		return mcpCallResult{}, fmt.Errorf("finding the p202 binary: %w", err)
	}
	child := osexec.CommandContext(ctx, exe, args...)
	// The arguments are all the child reads: a command that would ask a
	// question then reads end-of-input and refuses with the flag that
	// answers it, instead of reading the protocol.
	child.Stdin = bytes.NewReader(input)
	child.Env = append(os.Environ(), api.RequestIDEnv+"="+requestID)
	child.WaitDelay = 5 * time.Second
	var stdout, stderr bytes.Buffer
	child.Stdout, child.Stderr = &stdout, &stderr
	err = child.Run()
	res := mcpCallResult{Stdout: stdout.Bytes(), Stderr: stderr.Bytes()}
	var exitErr *osexec.ExitError
	switch {
	case errors.Is(ctx.Err(), context.DeadlineExceeded):
		return res, errMCPTimedOut
	case errors.Is(ctx.Err(), context.Canceled):
		return res, errMCPCancelled
	case err == nil:
	case errors.As(err, &exitErr) && exitErr.ExitCode() >= 0:
		res.ExitCode = exitErr.ExitCode()
	default:
		return res, err
	}
	return res, nil
}

// mcpRunFailure is the result when the call did not finish. A write that
// was stopped may already have reached the install, so it is never
// reported as "did not run" (CLAUDE.md #13); the id finds what it did in the
// install's request log.
func mcpRunFailure(tool string, readOnly bool, requestID string, err error) *mcp.CallToolResult {
	if readOnly {
		return mcpErrorResultFor(requestID, fmt.Sprintf("%s did not finish: %v", tool, err), "server", "Try again; a read changes nothing.")
	}
	return mcpErrorResultFor(requestID, fmt.Sprintf("%s did not finish: %v. The install may have made the change anyway.", tool, err), "server",
		"Look with the matching list or get tool before trying again, so the change is not made twice.")
}

// mcpShapeResult turns a call's output into the tool result: stdout on
// success (or what the command said on stderr when a write prints no data),
// the JSON error envelope from stderr on failure. An answer over
// mcpMaxResultChars is not cut short: a read is refused with how to ask for
// less; a write that succeeded is reported as succeeded, without the answer.
// mcpChangeIDInAnswer finds the proposal's id in a staged write's answer.
var mcpChangeIDInAnswer = regexp.MustCompile(`"change_id"\s*:\s*"(chg_[A-Za-z0-9]{1,64})"`)

// mcpChangeIDs lists every proposal id an answer names, once each, in order.
func mcpChangeIDs(out string) []string {
	var ids []string
	seen := map[string]bool{}
	for _, m := range mcpChangeIDInAnswer.FindAllStringSubmatch(out, -1) {
		if !seen[m[1]] {
			seen[m[1]] = true
			ids = append(ids, m[1])
		}
	}
	return ids
}

// mcpMayPropose reports whether a call of the tool can answer a proposal on
// a server that is not --staged: a removal always waits for a person.
func mcpMayPropose(name string) bool {
	spec, ok := findMCPSpec(name)
	return ok && (spec.removes() || spec.MayRemove)
}

func mcpShapeResult(r mcpCallResult, readOnly, staged bool) *mcp.CallToolResult {
	out := strings.TrimSpace(string(r.Stdout))
	errText := strings.TrimSpace(string(r.Stderr))
	if r.ExitCode != 0 {
		text := errText
		if text == "" {
			text = out
		}
		if text == "" {
			return mcpErrorResult(fmt.Sprintf("the command exited %d without saying why", r.ExitCode), "server", "")
		}
		content := []mcp.Content{&mcp.TextContent{Text: text}}
		if errText != "" && out != "" && utf8.RuneCountInString(out)+utf8.RuneCountInString(errText) <= mcpMaxResultChars {
			// A partial failure answers what was done before it failed (each
			// of a list's items): without it the model sends the done ones
			// again.
			content = append(content, &mcp.TextContent{Text: "The command's answer, before it failed: " + out})
		}
		return &mcp.CallToolResult{IsError: true, Content: content}
	}
	if out == "" {
		out = errText
		errText = ""
	}
	if out == "" {
		out = `{"ok":true}`
	}
	if size := utf8.RuneCountInString(out) + utf8.RuneCountInString(errText); size > mcpMaxResultChars {
		if ids := mcpChangeIDs(out); !readOnly && staged && len(ids) > 0 {
			// Under --staged a write records proposals; nothing changed yet.
			body, err := json.Marshal(map[string]interface{}{
				"ok": true, "staged": true, "change_ids": ids,
				"note": fmt.Sprintf("The change was proposed, not made: it waits for the user to apply it. Its answer is %d characters, too long to show; look at the proposals with change_show.", size),
			})
			if err != nil {
				return mcpErrorResult("the proposal was recorded, but its summary could not be encoded", "server", "List proposals with change_list.")
			}
			return &mcp.CallToolResult{Content: []mcp.Content{&mcp.TextContent{Text: string(body)}}}
		}
		if !readOnly && staged {
			// No proposal id in the answer: say neither that it was made nor
			// that it was only proposed.
			return &mcp.CallToolResult{Content: []mcp.Content{&mcp.TextContent{Text: fmt.Sprintf(
				`{"ok":true,"note":"The command succeeded. Its answer is %d characters, too long to show; change_list shows any proposal it recorded, and the matching get or list tool what it changed."}`, size)}}}
		}
		if !readOnly {
			return &mcp.CallToolResult{Content: []mcp.Content{&mcp.TextContent{Text: fmt.Sprintf(
				`{"ok":true,"note":"The change was made. Its answer is %d characters, too long to show; look at the result with the matching get or list tool."}`, size)}}}
		}
		return mcpErrorResult(fmt.Sprintf("the answer is %d characters, and this connector returns at most %d; nothing is shown rather than part of it", size, mcpMaxResultChars),
			"validation", "Ask for less: a smaller limit (with offset for the next page), a narrower filter or period, or fewer rows per report.")
	}
	content := []mcp.Content{&mcp.TextContent{Text: out}}
	if errText != "" {
		content = append(content, &mcp.TextContent{Text: "Notes from the command: " + errText})
	}
	return &mcp.CallToolResult{Content: content}
}

func mcpErrorResult(message, category, hint string) *mcp.CallToolResult {
	return mcpErrorResultFor("", message, category, hint)
}

func mcpErrorResultFor(requestID, message, category, hint string) *mcp.CallToolResult {
	envelope := map[string]string{"category": category, "message": message}
	if requestID != "" {
		envelope["request_id"] = requestID
	}
	if hint != "" {
		envelope["hint"] = hint
	}
	body, err := json.Marshal(map[string]map[string]string{"error": envelope})
	if err != nil {
		body = []byte(`{"error":{"category":"server","message":"the tool failed, and its error could not be encoded"}}`)
	}
	return &mcp.CallToolResult{IsError: true, Content: []mcp.Content{&mcp.TextContent{Text: string(body)}}}
}
