package api

import (
	"crypto/rand"
	"encoding/hex"
	"net/http"
	"os"
	"regexp"
	"sync"
)

const (
	// RequestIDHeader names a request to the server, which answers with it
	// and writes it in its request log.
	RequestIDHeader = "X-P202-Request-Id"
	// RequestIDEnv is the id a caller chose for everything this process
	// sends: `p202 mcp` gives each tool call's own to the command it runs.
	RequestIDEnv = "P202_REQUEST_ID"
)

// The server's own rule (api/v3/Support/RequestLog.php); it replaces an id
// that breaks it, so one is not sent.
var requestIDPattern = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._-]{7,63}$`)

var requestID struct {
	mu   sync.Mutex
	id   string
	sent bool
}

// NewRequestID is a random id.
func NewRequestID() string {
	b := make([]byte, 16)
	// crypto/rand.Read never fails: it ends the program first.
	_, _ = rand.Read(b)
	return hex.EncodeToString(b)
}

// nameRequest puts the command's id on a request, making it on the first.
func nameRequest(req *http.Request) {
	requestID.mu.Lock()
	defer requestID.mu.Unlock()
	if requestID.id == "" {
		requestID.id = os.Getenv(RequestIDEnv)
		if !requestIDPattern.MatchString(requestID.id) {
			requestID.id = NewRequestID()
		}
	}
	requestID.sent = true
	req.Header.Set(RequestIDHeader, requestID.id)
}

// RequestID is the id the running command's requests carried, and "" when it
// has sent none.
func RequestID() string {
	requestID.mu.Lock()
	defer requestID.mu.Unlock()
	if !requestID.sent {
		return ""
	}
	return requestID.id
}

func forgetRequestID() {
	requestID.mu.Lock()
	defer requestID.mu.Unlock()
	requestID.id, requestID.sent = "", false
}
