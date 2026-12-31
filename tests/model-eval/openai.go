package main

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"strconv"
	"strings"
	"time"
)

// openaiProvider speaks the chat-completions API, which other providers and
// local servers offer too.
type openaiProvider struct {
	key, baseURL, model, effort string
	hc                          *http.Client
}

type chatMessage struct {
	Role       string          `json:"role"`
	Content    *string         `json:"content"`
	ToolCalls  json.RawMessage `json:"tool_calls,omitempty"`
	ToolCallID string          `json:"tool_call_id,omitempty"`
}

type openaiConversation struct {
	p        *openaiProvider
	messages []chatMessage
}

func (p *openaiProvider) Start(system, prompt string) Conversation {
	c := &openaiConversation{p: p}
	if system != "" {
		c.messages = append(c.messages, chatMessage{Role: "system", Content: &system})
	}
	c.messages = append(c.messages, chatMessage{Role: "user", Content: &prompt})
	return c
}

type chatRequest struct {
	Model               string        `json:"model"`
	Messages            []chatMessage `json:"messages"`
	Tools               []any         `json:"tools"`
	MaxCompletionTokens int           `json:"max_completion_tokens"`
	ReasoningEffort     string        `json:"reasoning_effort,omitempty"`
}

type chatResponse struct {
	Choices []struct {
		FinishReason string `json:"finish_reason"`
		Message      struct {
			Content   *string         `json:"content"`
			Refusal   *string         `json:"refusal"`
			ToolCalls json.RawMessage `json:"tool_calls"`
		} `json:"message"`
	} `json:"choices"`
	Usage *struct {
		PromptTokens     *int64 `json:"prompt_tokens"`
		CompletionTokens *int64 `json:"completion_tokens"`
		Details          struct {
			CachedTokens     int64  `json:"cached_tokens"`
			CacheWriteTokens *int64 `json:"cache_write_tokens"`
		} `json:"prompt_tokens_details"`
	} `json:"usage"`
}

func (c *openaiConversation) Next(ctx context.Context, results []ToolResult) (Reply, error) {
	messages := c.messages[:len(c.messages):len(c.messages)]
	for _, r := range results {
		messages = append(messages, chatMessage{Role: "tool", ToolCallID: r.ID, Content: &r.Output})
	}
	body, err := json.Marshal(chatRequest{
		Model:    c.p.model,
		Messages: messages,
		Tools: []any{map[string]any{"type": "function", "function": map[string]any{
			"name":        toolName,
			"description": toolDescription,
			"parameters":  map[string]any{"type": "object", "properties": toolProperties, "required": []string{"args"}},
		}}},
		MaxCompletionTokens: maxOutputTokens,
		ReasoningEffort:     c.p.effort,
	})
	if err != nil {
		return Reply{}, fmt.Errorf("encoding the request: %w", err)
	}
	ctx, cancel := context.WithTimeout(ctx, requestTimeout)
	defer cancel()
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, strings.TrimRight(c.p.baseURL, "/")+"/chat/completions", bytes.NewReader(body))
	if err != nil {
		return Reply{}, fmt.Errorf("building the request: %w", err)
	}
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Authorization", "Bearer "+c.p.key)
	resp, err := c.p.hc.Do(req)
	if err != nil {
		return Reply{}, noAnswer(err)
	}
	defer resp.Body.Close()
	raw, err := io.ReadAll(io.LimitReader(resp.Body, 8<<20))
	if err != nil {
		return Reply{}, noAnswer(err)
	}
	if resp.StatusCode != http.StatusOK {
		var refused struct {
			Error struct {
				Type string `json:"type"`
				Code any    `json:"code"` // a string, a number or null, by provider
			} `json:"error"`
		}
		code := ""
		if json.Unmarshal(raw, &refused) == nil {
			if s, ok := refused.Error.Code.(string); ok {
				code = machineCode(s)
			}
			if code == "" {
				code = machineCode(refused.Error.Type)
			}
		}
		return Reply{}, &APIError{Status: resp.StatusCode, Code: code, RetryAfter: retryAfter(resp.Header)}
	}
	var out chatResponse
	if err := json.Unmarshal(raw, &out); err != nil || len(out.Choices) == 0 {
		return Reply{}, &APIError{Code: "an answer that is not a chat completion", MayBill: true, Err: err}
	}
	choice := out.Choices[0]
	reply := Reply{Reason: choice.FinishReason}
	if choice.Message.Content != nil {
		reply.Text = *choice.Message.Content
	}
	var calls []struct {
		ID       string `json:"id"`
		Function struct {
			Name      string `json:"name"`
			Arguments string `json:"arguments"`
		} `json:"function"`
	}
	if len(choice.Message.ToolCalls) > 0 {
		if err := json.Unmarshal(choice.Message.ToolCalls, &calls); err != nil {
			return Reply{}, &APIError{Code: "tool calls that cannot be read", MayBill: true, Err: err}
		}
	}
	for _, call := range calls {
		reply.Calls = append(reply.Calls, parseToolCall(call.ID, call.Function.Name, call.Function.Arguments))
	}
	switch {
	case choice.Message.Refusal != nil && *choice.Message.Refusal != "", choice.FinishReason == "content_filter":
		reply.Stop = StopRefusal
	case choice.FinishReason == "length":
		reply.Stop = StopLength
	// Some servers finish a tool call with "stop".
	case len(calls) > 0 && (choice.FinishReason == "tool_calls" || choice.FinishReason == "stop"):
		reply.Stop = StopTools
	case choice.FinishReason == "stop":
		reply.Stop = StopDone
	default:
		reply.Stop = StopUnknown
	}
	if u := out.Usage; u != nil && u.PromptTokens != nil && u.CompletionTokens != nil {
		cached := min(max(u.Details.CachedTokens, 0), *u.PromptTokens)
		// Without a figure for what was written to the cache, all of it may
		// have been, which is the dearer reading.
		written := *u.PromptTokens - cached
		if w := u.Details.CacheWriteTokens; w != nil {
			written = min(max(*w, 0), written)
		}
		reply.Usage = &Usage{Input: *u.PromptTokens - cached - written, CacheRead: cached, CacheWrite: written, Output: *u.CompletionTokens}
	}
	assistant := chatMessage{Role: "assistant", Content: choice.Message.Content}
	if len(calls) > 0 {
		assistant.ToolCalls = choice.Message.ToolCalls
	}
	c.messages = append(messages, assistant)
	return reply, nil
}

func retryAfter(h http.Header) time.Duration {
	s, err := strconv.ParseFloat(h.Get("Retry-After"), 64)
	if err != nil || !(s > 0) {
		return 0
	}
	return time.Duration(min(s, 3600) * float64(time.Second))
}
