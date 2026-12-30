package api

import (
	"errors"
	"fmt"
	"io"
	"log"
	"net"
	"net/http"
	"net/http/httptest"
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

// A server whose certificate is not accepted, or that does not speak TLS, was
// sent no request.
func TestNothingRanOnAServerTLSWasNotAgreedWith(t *testing.T) {
	requests := 0
	handler := http.HandlerFunc(func(http.ResponseWriter, *http.Request) { requests++ })
	untrusted := httptest.NewUnstartedServer(handler)
	untrusted.Config.ErrorLog = log.New(io.Discard, "", 0)
	untrusted.StartTLS()
	defer untrusted.Close()
	plain := httptest.NewServer(handler)
	defer plain.Close()
	for name, address := range map[string]string{
		"certificate not trusted": untrusted.URL,
		"no TLS":                  "https" + plain.URL[len("http"):],
	} {
		_, err := newTestClient(address).Post("attribution/queue/retry", nil)
		if err == nil || requests != 0 {
			t.Fatalf("%s: err %v, %d requests", name, err, requests)
		}
		if ErrorCategory(err) != "network" || MayHaveRun(err) {
			t.Errorf("%s: %v: category %s, MayHaveRun %v, want network and false", name, err, ErrorCategory(err), MayHaveRun(err))
		}
	}
}
