package api

import (
	"errors"
	"fmt"
	"net"
	"net/url"
	"testing"
)

// A request may have been carried out when its answer was lost or a server
// failure stands in for it, and was not when nothing was connected to, the
// server refused it, or it said an outside service was not reached.
func TestMayHaveRun(t *testing.T) {
	for name, tc := range map[string]struct {
		err  error
		want bool
	}{
		"no answer":         {&RequestError{Kind: "network", Op: "send_request", Err: &url.Error{Op: "Post", Err: errors.New("EOF")}}, true},
		"answer cut short":  {&RequestError{Kind: "network", Op: "read_response", Err: errors.New("unexpected EOF")}, true},
		"not connected":     {&RequestError{Kind: "network", Op: "send_request", Err: &url.Error{Op: "Post", Err: &net.OpError{Op: "dial", Err: errors.New("connection refused")}}}, false},
		"not built":         {&RequestError{Kind: "validation", Op: "build_path", Err: errors.New("no")}, false},
		"server error":      {&APIError{Status: 500, Message: "Internal server error"}, true},
		"proxy gave up":     {&APIError{Status: 504, Message: "HTTP 504"}, true},
		"refused":           {&APIError{Status: 422, Message: "no"}, false},
		"upgrade pending":   {&APIError{Status: 503, Code: "upgrade_pending"}, false},
		"platform not read": {&APIError{Status: 503, Raw: map[string]interface{}{"details": map[string]interface{}{"upstream": "openai_ads"}}}, false},
		"wrapped":           {fmt.Errorf("retrying: %w", &APIError{Status: 500}), true},
		"none":              {nil, false},
	} {
		if got := MayHaveRun(tc.err); got != tc.want {
			t.Errorf("%s: MayHaveRun = %v, want %v", name, got, tc.want)
		}
	}
}
