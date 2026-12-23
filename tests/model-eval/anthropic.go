package main

import (
	"context"
	"errors"
	"net/http"
	"strings"

	"github.com/anthropics/anthropic-sdk-go/v2"
	"github.com/anthropics/anthropic-sdk-go/v2/option"
)

type anthropicProvider struct {
	client anthropic.Client
	model  string
}

func newAnthropic(key, baseURL, model string, hc *http.Client) *anthropicProvider {
	opts := []option.RequestOption{
		option.WithoutEnvironmentDefaults(),
		option.WithAPIKey(key),
		option.WithHTTPClient(hc),
		// The conversation retries: each try is checked against the cap.
		option.WithMaxRetries(0),
		option.WithRequestTimeout(requestTimeout),
	}
	if baseURL != "" {
		opts = append(opts, option.WithBaseURL(baseURL))
	}
	return &anthropicProvider{client: anthropic.NewClient(opts...), model: model}
}

type anthropicConversation struct {
	p      *anthropicProvider
	params anthropic.MessageNewParams
}

func (p *anthropicProvider) Start(system, prompt string) Conversation {
	params := anthropic.MessageNewParams{
		Model:        p.model,
		MaxTokens:    maxOutputTokens,
		CacheControl: anthropic.NewCacheControlEphemeralParam(),
		OutputConfig: anthropic.OutputConfigParam{Effort: anthropic.OutputConfigEffortMedium},
		Tools: []anthropic.ToolUnionParam{{OfTool: &anthropic.ToolParam{
			Name:        toolName,
			Description: anthropic.String(toolDescription),
			InputSchema: anthropic.ToolInputSchemaParam{Properties: toolProperties, Required: []string{"args"}},
		}}},
		Messages: []anthropic.MessageParam{anthropic.NewUserMessage(anthropic.NewTextBlock(prompt))},
	}
	if system != "" {
		params.System = []anthropic.TextBlockParam{{Text: system}}
	}
	// No refusal fallback: another model's answer is not this model's figure.
	return &anthropicConversation{p: p, params: params}
}

func (c *anthropicConversation) Next(ctx context.Context, results []ToolResult) (Reply, error) {
	params := c.params
	if len(results) > 0 {
		blocks := make([]anthropic.ContentBlockParamUnion, 0, len(results))
		for _, r := range results {
			blocks = append(blocks, anthropic.NewToolResultBlock(r.ID, r.Output, r.IsError))
		}
		params.Messages = append(params.Messages[:len(params.Messages):len(params.Messages)], anthropic.NewUserMessage(blocks...))
	}
	msg, err := c.p.client.Messages.New(ctx, params)
	if err != nil {
		var refused *anthropic.Error
		if errors.As(err, &refused) {
			code := machineCode(string(refused.ErrorCode()))
			if code == "" {
				code = machineCode(string(refused.Type()))
			}
			e := &APIError{Status: refused.StatusCode, Code: code, Err: err}
			if refused.Response != nil {
				e.RetryAfter = retryAfter(refused.Response.Header)
			}
			return Reply{}, e
		}
		return Reply{}, noAnswer(err)
	}
	reply := Reply{Reason: string(msg.StopReason)}
	switch msg.StopReason {
	case anthropic.StopReasonToolUse:
		reply.Stop = StopTools
	case anthropic.StopReasonEndTurn, anthropic.StopReasonStopSequence:
		reply.Stop = StopDone
	case anthropic.StopReasonMaxTokens, anthropic.StopReasonModelContextWindowExceeded:
		reply.Stop = StopLength
	case anthropic.StopReasonRefusal:
		reply.Stop = StopRefusal
	default:
		reply.Stop = StopUnknown
	}
	if msg.Usage.JSON.InputTokens.Valid() && msg.Usage.JSON.OutputTokens.Valid() {
		reply.Usage = &Usage{
			Input:      msg.Usage.InputTokens,
			CacheRead:  msg.Usage.CacheReadInputTokens,
			CacheWrite: msg.Usage.CacheCreationInputTokens,
			Output:     msg.Usage.OutputTokens,
		}
	}
	var text []string
	for _, block := range msg.Content {
		switch b := block.AsAny().(type) {
		case anthropic.TextBlock:
			text = append(text, b.Text)
		case anthropic.ToolUseBlock:
			reply.Calls = append(reply.Calls, parseToolCall(b.ID, b.Name, b.JSON.Input.Raw()))
		}
	}
	reply.Text = strings.Join(text, "")
	params.Messages = append(params.Messages[:len(params.Messages):len(params.Messages)], msg.ToParam())
	c.params = params
	return reply, nil
}
