// Package fakemodel is a stand-in for the two model APIs the eval speaks: the
// Anthropic Messages API and OpenAI's chat completions. It refuses a request
// the real one would refuse, answers by a script, and can fail on request.
// Nothing it answers comes from a model.
package fakemodel

import (
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"slices"
	"strings"
	"sync"
	"time"
)

// Turn is what the script sees: the task, the system text, and every tool
// result so far.
type Turn struct {
	N       int // of the request, over the server's life, from 1
	Prompt  string
	Task    string
	System  string
	Results []string
}

// Answer is one reply. Calls are tool calls, each a list of arguments; Raw
// calls send their text as the tool's input instead.
type Answer struct {
	Text  string
	Calls [][]string
	Raw   []string
	Fault Fault
}

// Fault is a way for the reply to go wrong.
type Fault string

const (
	NoFault     Fault = ""
	RateLimited Fault = "429"
	ServerError Fault = "500"
	BadKey      Fault = "401"
	Refusal     Fault = "refusal"
	TooLong     Fault = "too-long"
	NoUsage     Fault = "no-usage"
	Garbage     Fault = "garbage"
	Dropped     Fault = "dropped"
	Slow        Fault = "slow"
)

type Server struct {
	Key    string
	Script func(Turn) Answer
	// RetryAfter is sent with a 429.
	RetryAfter string

	mu       sync.Mutex
	requests int
	billed   []Bill
	refused  []string
}

// Bill is what one answered request used.
type Bill struct {
	Model                                string
	Input, CacheRead, CacheWrite, Output int64
}

func (s *Server) Requests() int {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.requests
}

func (s *Server) Billed() []Bill {
	s.mu.Lock()
	defer s.mu.Unlock()
	return slices.Clone(s.billed)
}

// Refused lists the requests a real API would not have taken, and why.
func (s *Server) Refused() []string {
	s.mu.Lock()
	defer s.mu.Unlock()
	return slices.Clone(s.refused)
}

func (s *Server) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	body, err := io.ReadAll(r.Body)
	if err != nil {
		http.Error(w, err.Error(), http.StatusBadRequest)
		return
	}
	s.mu.Lock()
	s.requests++
	n := s.requests
	s.mu.Unlock()
	switch r.Method + " " + r.URL.Path {
	case "POST /v1/messages":
		s.messages(w, r, body, n)
	case "POST /v1/chat/completions":
		s.chat(w, r, body, n)
	default:
		s.refuse(w, 404, "not_found_error", "no such endpoint: "+r.Method+" "+r.URL.Path)
	}
}

func (s *Server) refuse(w http.ResponseWriter, status int, code, why string) {
	s.mu.Lock()
	s.refused = append(s.refused, why)
	s.mu.Unlock()
	fail(w, status, code, why)
}

func fail(w http.ResponseWriter, status int, code, message string) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	send(w, map[string]any{"type": "error", "error": map[string]any{"type": code, "message": message}})
}

func send(w http.ResponseWriter, v any) {
	if err := json.NewEncoder(w).Encode(v); err != nil {
		fmt.Fprintf(w, "encoding: %v", err)
	}
}

// broken answers the faults that are the same on both APIs.
func (s *Server) broken(w http.ResponseWriter, r *http.Request, f Fault) bool {
	switch f {
	case RateLimited:
		if s.RetryAfter != "" {
			w.Header().Set("Retry-After", s.RetryAfter)
		}
		fail(w, 429, "rate_limit_error", "slow down")
	case ServerError:
		fail(w, 500, "api_error", "internal error")
	case BadKey:
		fail(w, 401, "authentication_error", "Incorrect API key provided: "+s.Key)
	case Garbage:
		w.Header().Set("Content-Type", "application/json")
		w.Write([]byte(`{"id": "msg_`))
	case Dropped:
		panic(http.ErrAbortHandler)
	case Slow:
		select {
		case <-r.Context().Done():
		case <-time.After(10 * time.Second):
		}
	default:
		return false
	}
	return true
}

func (s *Server) bill(model string, prefix, fresh, out int) Bill {
	b := Bill{Model: model, CacheRead: int64(prefix / 4), CacheWrite: int64(fresh / 4), Input: 5, Output: int64(out/4 + 20)}
	s.mu.Lock()
	s.billed = append(s.billed, b)
	s.mu.Unlock()
	return b
}

func task(prompt string) string {
	_, rest, _ := strings.Cut(prompt, "THE TASK:\n")
	text, _, _ := strings.Cut(rest, "\n\nEnd your reply")
	return text
}

type block struct {
	Type      string          `json:"type"`
	Text      string          `json:"text"`
	ID        string          `json:"id"`
	ToolUseID string          `json:"tool_use_id"`
	Input     json.RawMessage `json:"input"`
	Content   json.RawMessage `json:"content"`
}

func (s *Server) messages(w http.ResponseWriter, r *http.Request, body []byte, n int) {
	bad := func(why string) { s.refuse(w, 400, "invalid_request_error", why) }
	// The API takes the key either way; the SDK sends the second.
	if r.Header.Get("X-Api-Key") != s.Key && r.Header.Get("Authorization") != "Bearer "+s.Key {
		s.refuse(w, 401, "authentication_error", "wrong key")
		return
	}
	if v := r.Header.Get("Anthropic-Version"); v != "2026-10-21" {
		bad("anthropic-version " + v)
		return
	}
	var in struct {
		Model     string `json:"model"`
		MaxTokens int    `json:"max_tokens"`
		System    []block
		Tools     []struct {
			Name        string `json:"name"`
			InputSchema struct {
				Type string `json:"type"`
			} `json:"input_schema"`
		} `json:"tools"`
		Messages []struct {
			Role    string  `json:"role"`
			Content []block `json:"content"`
		} `json:"messages"`
	}
	var fields map[string]json.RawMessage
	if err := json.Unmarshal(body, &in); err != nil {
		bad("unreadable body: " + err.Error())
		return
	}
	if err := json.Unmarshal(body, &fields); err != nil {
		bad(err.Error())
		return
	}
	for _, gone := range []string{"temperature", "top_p", "top_k"} {
		if _, ok := fields[gone]; ok {
			bad(gone + " is not a field of this version")
			return
		}
	}
	if in.Model == "" || in.MaxTokens < 1 || len(in.Tools) != 1 || in.Tools[0].InputSchema.Type != "object" ||
		len(in.Messages) == 0 || in.Messages[0].Role != "user" || in.Messages[len(in.Messages)-1].Role != "user" {
		bad("model, max_tokens, one tool with an object schema, and messages from user to user are required")
		return
	}
	t := Turn{N: n}
	for _, b := range in.System {
		t.System += b.Text
	}
	t.Prompt = in.Messages[0].Content[0].Text
	t.Task = task(t.Prompt)
	var open []string
	for _, m := range in.Messages {
		var answered []string
		for _, b := range m.Content {
			switch b.Type {
			case "tool_use":
				open = append(open, b.ID)
			case "tool_result":
				answered = append(answered, b.ToolUseID)
				var parts []block
				if err := json.Unmarshal(b.Content, &parts); err != nil || len(parts) != 1 {
					bad("a tool_result without one text block")
					return
				}
				t.Results = append(t.Results, parts[0].Text)
			}
		}
		if m.Role == "user" && !slices.Equal(open, answered) {
			bad(fmt.Sprintf("tool_use ids %v were answered by tool_result ids %v", open, answered))
			return
		}
		if m.Role == "user" {
			open = nil
		}
	}
	a := s.Script(t)
	if s.broken(w, r, a.Fault) {
		return
	}
	stop := "end_turn"
	content := []any{map[string]any{"type": "thinking", "thinking": "", "signature": fmt.Sprintf("sig-%d", n)}}
	if a.Text != "" {
		content = append(content, map[string]any{"type": "text", "text": a.Text})
	}
	for i, args := range a.Calls {
		stop = "tool_use"
		content = append(content, map[string]any{"type": "tool_use", "id": fmt.Sprintf("toolu_%d_%d", n, i), "name": "p202", "input": map[string]any{"args": args}})
	}
	for i, raw := range a.Raw {
		stop = "tool_use"
		var input any = map[string]any{"arguments": raw} // this API sends an object, whatever is in it
		content = append(content, map[string]any{"type": "tool_use", "id": fmt.Sprintf("toolu_%d_r%d", n, i), "name": "p202", "input": input})
	}
	switch a.Fault {
	case Refusal:
		stop, content = "refusal", []any{}
	case TooLong:
		stop = "max_tokens"
	}
	out := map[string]any{"id": fmt.Sprintf("msg_%d", n), "type": "message", "role": "assistant", "model": in.Model,
		"content": content, "stop_reason": stop, "stop_sequence": nil}
	b := s.bill(in.Model, prefixOf(body, len(t.Results) > 0), len(body), len(a.Text))
	if a.Fault != NoUsage {
		out["usage"] = map[string]any{"input_tokens": b.Input, "cache_read_input_tokens": b.CacheRead,
			"cache_creation_input_tokens": b.CacheWrite, "output_tokens": b.Output}
	}
	w.Header().Set("Content-Type", "application/json")
	send(w, out)
}

// prefixOf is a stand-in for what the last request had cached.
func prefixOf(body []byte, later bool) int {
	if later {
		return len(body) / 2
	}
	return 0
}

func (s *Server) chat(w http.ResponseWriter, r *http.Request, body []byte, n int) {
	bad := func(why string) { s.refuse(w, 400, "invalid_request_error", why) }
	if r.Header.Get("Authorization") != "Bearer "+s.Key {
		s.refuse(w, 401, "invalid_request_error", "wrong Authorization")
		return
	}
	var in struct {
		Model               string `json:"model"`
		MaxCompletionTokens int    `json:"max_completion_tokens"`
		Tools               []struct {
			Type     string `json:"type"`
			Function struct {
				Name string `json:"name"`
			} `json:"function"`
		} `json:"tools"`
		Messages []struct {
			Role       string  `json:"role"`
			Content    *string `json:"content"`
			ToolCallID string  `json:"tool_call_id"`
			ToolCalls  []struct {
				ID string `json:"id"`
			} `json:"tool_calls"`
		} `json:"messages"`
	}
	if err := json.Unmarshal(body, &in); err != nil {
		bad("unreadable body: " + err.Error())
		return
	}
	if in.Model == "" || in.MaxCompletionTokens < 1 || len(in.Tools) != 1 || in.Tools[0].Type != "function" || len(in.Messages) == 0 {
		bad("model, max_completion_tokens, one function tool and messages are required")
		return
	}
	t := Turn{N: n}
	var open []string
	for _, m := range in.Messages {
		if m.Role != "tool" && len(open) > 0 {
			bad(fmt.Sprintf("tool_call_ids %v did not get a response", open))
			return
		}
		switch m.Role {
		case "system":
			t.System = *m.Content
		case "user":
			t.Prompt = *m.Content
			t.Task = task(t.Prompt)
		case "assistant":
			if m.Content == nil && len(m.ToolCalls) == 0 {
				bad("an assistant message with neither content nor tool_calls")
				return
			}
			for _, c := range m.ToolCalls {
				open = append(open, c.ID)
			}
		case "tool":
			i := slices.Index(open, m.ToolCallID)
			if i < 0 || m.Content == nil {
				bad("a tool message for no open call: " + m.ToolCallID)
				return
			}
			open = slices.Delete(open, i, i+1)
			t.Results = append(t.Results, *m.Content)
		}
	}
	if len(open) > 0 {
		bad(fmt.Sprintf("tool_call_ids %v did not get a response", open))
		return
	}
	a := s.Script(t)
	if s.broken(w, r, a.Fault) {
		return
	}
	message := map[string]any{"role": "assistant", "content": nil, "refusal": nil}
	if a.Text != "" {
		message["content"] = a.Text
	}
	var calls []any
	add := func(arguments string) {
		calls = append(calls, map[string]any{"id": fmt.Sprintf("call_%d_%d", n, len(calls)), "type": "function",
			"function": map[string]any{"name": "p202", "arguments": arguments}})
	}
	for _, args := range a.Calls {
		raw, err := json.Marshal(map[string]any{"args": args})
		if err != nil {
			fail(w, 500, "api_error", err.Error())
			return
		}
		add(string(raw))
	}
	for _, raw := range a.Raw {
		add(raw)
	}
	finish := "stop"
	if len(calls) > 0 {
		finish, message["tool_calls"] = "tool_calls", calls
	}
	switch a.Fault {
	case Refusal:
		finish = "stop"
		message = map[string]any{"role": "assistant", "content": nil, "refusal": "I can't help with that."}
	case TooLong:
		finish = "length"
	}
	out := map[string]any{"id": fmt.Sprintf("chatcmpl-%d", n), "object": "chat.completion", "model": in.Model,
		"choices": []any{map[string]any{"index": 0, "message": message, "finish_reason": finish}}}
	b := s.bill(in.Model, prefixOf(body, len(t.Results) > 0), len(body), len(a.Text))
	if a.Fault != NoUsage {
		out["usage"] = map[string]any{"prompt_tokens": b.Input + b.CacheRead + b.CacheWrite, "completion_tokens": b.Output,
			"prompt_tokens_details": map[string]any{"cached_tokens": b.CacheRead, "cache_write_tokens": b.CacheWrite}}
	}
	w.Header().Set("Content-Type", "application/json")
	send(w, out)
}
