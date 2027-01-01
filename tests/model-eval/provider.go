package main

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"net"
	"regexp"
	"slices"
	"strings"
	"time"
)

const (
	// maxOutputTokens bounds one reply, thinking included. An answer is a few
	// lines; the bound is what a call can cost at most.
	maxOutputTokens = 8000
	requestTimeout  = 120 * time.Second

	toolName        = "p202"
	toolDescription = "Run the p202 command-line tool once. Give its arguments as a list of strings, one element per argument, " +
		"without the leading p202: `p202 campaign --help` is {\"args\": [\"campaign\", \"--help\"]}. There is no shell: pipes, " +
		"redirection, quotes and variables reach p202 as they are written. The result is the exit status, then what p202 printed. " +
		"Long output is cut."
)

// toolProperties is the tool's input, as JSON Schema.
var toolProperties = map[string]any{
	"args": map[string]any{"type": "array", "items": map[string]any{"type": "string"}, "description": "p202's arguments, in order"},
}

// Provider is one model behind one API.
type Provider interface {
	// Start opens a conversation. system may be empty.
	Start(system, prompt string) Conversation
}

// Conversation sends one request per Next: the first with the prompt, the
// others with the results of every tool call the last reply made.
type Conversation interface {
	Next(ctx context.Context, results []ToolResult) (Reply, error)
}

type ToolResult struct {
	ID      string `json:"id"`
	Output  string `json:"output"`
	IsError bool   `json:"is_error"`
}

// ToolCall is a call the model made. Problem says why it cannot be run.
type ToolCall struct {
	ID      string   `json:"id"`
	Args    []string `json:"args"`
	Problem string   `json:"problem,omitempty"`
}

type Reply struct {
	Text  string
	Calls []ToolCall
	Stop  Stop
	// Reason is the provider's own word for Stop.
	Reason string
	// Usage is nil when the reply came without its figures.
	Usage *Usage
}

type Stop int

const (
	StopDone Stop = iota
	StopTools
	StopLength
	StopRefusal
	StopUnknown
)

// APIError is an answer that is no reply. Status is 0 when none came.
type APIError struct {
	Status     int
	Code       string // the provider's machine-readable type or code
	RetryAfter time.Duration
	// MayBill: the request may have run although nothing readable came back.
	MayBill bool
	Err     error
}

func (e *APIError) Unwrap() error { return e.Err }

// Error leaves the provider's message out: a refused key can be quoted in it.
func (e *APIError) Error() string {
	switch {
	case e.Status != 0 && e.Code != "":
		return fmt.Sprintf("HTTP %d (%s)", e.Status, e.Code)
	case e.Status != 0:
		return fmt.Sprintf("HTTP %d", e.Status)
	default:
		return "no usable answer: " + e.Code
	}
}

// Retry says whether the same request can succeed later.
func (e *APIError) Retry() bool {
	return e.Status == 0 || e.Status == 408 || e.Status == 409 || e.Status == 429 || e.Status >= 500
}

// noAnswer is the APIError for a request that got no HTTP answer. One that
// never connected was not billed; any other may have been.
func noAnswer(err error) *APIError {
	var op *net.OpError
	dial := errors.As(err, &op) && op.Op == "dial"
	code := "connection lost"
	switch {
	case dial:
		code = "could not connect"
	case errors.Is(err, context.DeadlineExceeded):
		code = "timed out"
	}
	return &APIError{Code: code, MayBill: !dial, Err: err}
}

var oneWord = regexp.MustCompile(`^[A-Za-z0-9_.-]+$`)

// machineCode keeps a provider's error code only when it is one word.
func machineCode(s string) string {
	if len(s) <= 60 && oneWord.MatchString(s) {
		return s
	}
	return ""
}

// parseToolCall checks what the model asked for before anything runs.
func parseToolCall(id, name, input string) ToolCall {
	call := ToolCall{ID: id}
	if name != toolName {
		call.Problem = fmt.Sprintf("there is no tool %q; the only one is %s", name, toolName)
		return call
	}
	var in struct {
		Args *[]string `json:"args"`
	}
	dec := json.NewDecoder(strings.NewReader(input))
	dec.DisallowUnknownFields()
	if err := dec.Decode(&in); err != nil || dec.More() || in.Args == nil {
		call.Problem = `the arguments are not {"args": ["…", "…"]}, a list of strings`
		return call
	}
	args := *in.Args
	if len(args) > 0 && args[0] == "p202" {
		args = args[1:]
	}
	if len(args) > 64 || slices.ContainsFunc(args, func(a string) bool { return len(a) > 4096 || strings.ContainsRune(a, 0) }) {
		call.Problem = "at most 64 arguments of 4096 bytes each, without NUL bytes"
		return call
	}
	call.Args = args
	return call
}
