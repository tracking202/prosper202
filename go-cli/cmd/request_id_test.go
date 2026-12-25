//go:build !js

package cmd

import (
	"bytes"
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"os"
	"regexp"
	"strings"
	"sync"
	"testing"

	"p202/internal/api"

	"github.com/modelcontextprotocol/go-sdk/mcp"
)

// idInstall answers every request, 404 on /campaigns/{id}, and keeps the
// request ids it was sent.
type idInstall struct {
	mu  sync.Mutex
	ids []string
}

func (f *idInstall) serve(t *testing.T) {
	t.Helper()
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		f.mu.Lock()
		f.ids = append(f.ids, strings.Join(r.Header.Values(api.RequestIDHeader), "|"))
		f.mu.Unlock()
		w.Header().Set("Content-Type", "application/json")
		if strings.Contains(r.URL.Path, "/campaigns/") {
			w.WriteHeader(http.StatusNotFound)
			_, _ = w.Write([]byte(`{"error":true,"message":"Not found","status":404,"code":"not_found"}`))
			return
		}
		if !strings.HasSuffix(r.URL.Path, "/campaigns") {
			_, _ = w.Write([]byte(`{"data":{"principal":{"user_id":1,"user_name":"ann"}}}`))
			return
		}
		_, _ = w.Write([]byte(`{"data":[],"pagination":{"total":0,"limit":50,"offset":0}}`))
	}))
	t.Cleanup(srv.Close)
	home := t.TempDir()
	setTestHome(t, home)
	writeTestConfig(t, home, srv.URL, "test-key-123456")
}

// take is the one id every request since the last take carried.
func (f *idInstall) take(t *testing.T) string {
	t.Helper()
	f.mu.Lock()
	defer f.mu.Unlock()
	if len(f.ids) == 0 {
		t.Fatal("no request was sent")
	}
	for _, id := range f.ids {
		if id != f.ids[0] {
			t.Fatalf("one command sent several ids: %q", f.ids)
		}
	}
	id := f.ids[0]
	f.ids = nil
	return id
}

func runForStderr(args ...string) (int, string) {
	resetCommandState()
	var stderr bytes.Buffer
	code := 0
	captureStdout(func() { code = run(args, &stderr) })
	return code, stderr.String()
}

func requestIDIn(t *testing.T, envelope string) string {
	t.Helper()
	var e struct {
		Error struct {
			RequestID string `json:"request_id"`
		} `json:"error"`
	}
	if err := json.Unmarshal([]byte(envelope), &e); err != nil {
		t.Fatalf("not an envelope: %v\n%s", err, envelope)
	}
	return e.Error.RequestID
}

func TestEachCommandSendsOneRequestIDAndItsErrorSaysIt(t *testing.T) {
	t.Setenv(api.RequestIDEnv, "")
	install := &idInstall{}
	install.serve(t)

	if code, stderr := runForStderr("whoami", "--json"); code != 0 {
		t.Fatalf("whoami exited %d: %s", code, stderr)
	}
	if n := len(install.ids); n < 2 {
		t.Fatalf("whoami sent %d requests; this needs a command that sends several", n)
	}
	first := install.take(t)
	if !regexp.MustCompile(`^[0-9a-f]{32}$`).MatchString(first) {
		t.Fatalf("id %q", first)
	}

	code, stderr := runForStderr("campaign", "get", "7", "--json")
	second := install.take(t)
	if code == 0 || second == first {
		t.Fatalf("exit %d; ids %q then %q", code, first, second)
	}
	if got := requestIDIn(t, stderr); got != second {
		t.Fatalf("the envelope says %q, the request carried %q", got, second)
	}

	_, stderr = runForStderr("campaign", "get", "7", "--table")
	if id := install.take(t); !strings.Contains(stderr, "\nRequest id: "+id+"\n") {
		t.Fatalf("the text error does not say %s:\n%s", id, stderr)
	}

	// Refused before anything was sent: no id to look for, nor the last one's.
	_, stderr = runForStderr("campaign", "list", "--nope", "--json")
	if got := requestIDIn(t, stderr); got != "" || len(install.ids) != 0 {
		t.Fatalf("a command that sent nothing says %q (%d requests)", got, len(install.ids))
	}
}

func TestRequestIDFromTheEnvironment(t *testing.T) {
	install := &idInstall{}
	install.serve(t)
	for given, kept := range map[string]bool{
		"agent-run.42_a":         true,
		strings.Repeat("a", 64):  true,
		strings.Repeat("a", 65):  false,
		"short77":                false,
		"has space":              false,
		"line\nbreak":            false,
		"trailing-newline\n":     false,
		"-leading":               false,
		"id=1 status=200 user=1": false,
	} {
		t.Setenv(api.RequestIDEnv, given)
		if code, stderr := runForStderr("campaign", "list", "--json"); code != 0 {
			t.Fatalf("%q: exit %d: %s", given, code, stderr)
		}
		if got := install.take(t); (got == given) != kept || got == "" {
			t.Errorf("%q was sent as %q", given, got)
		}
	}
}

func TestEachToolCallHasItsOwnRequestID(t *testing.T) {
	// The server's own environment does not make every call one.
	t.Setenv(api.RequestIDEnv, "the-servers-own")
	install := &idInstall{}
	install.serve(t)
	session := connectMCPServer(t, "mcp")
	seen := map[string]bool{"the-servers-own": true}
	for _, call := range []*mcp.CallToolParams{
		{Name: "campaign_list"},
		{Name: "campaign_list"},
		{Name: "campaign_get", Arguments: map[string]any{"id": "7"}},
	} {
		res, err := session.CallTool(context.Background(), call)
		if err != nil {
			t.Fatal(err)
		}
		id := install.take(t)
		if seen[id] {
			t.Fatalf("%s repeated the id %q", call.Name, id)
		}
		seen[id] = true
		if res.Meta[mcpRequestIDMeta] != id {
			t.Fatalf("%s answered %v; its requests carried %s", call.Name, res.Meta, id)
		}
		if res.IsError != (call.Name == "campaign_get") {
			t.Fatalf("%s: error %v: %s", call.Name, res.IsError, mcpResultText(res))
		}
		if res.IsError && requestIDIn(t, mcpResultText(res)) != id {
			t.Fatalf("the envelope does not say %s: %s", id, mcpResultText(res))
		}
	}
}

// A new request in the client that skips nameRequest would be missing from
// the install's log.
func TestEveryAPIRequestIsNamed(t *testing.T) {
	src, err := os.ReadFile("../internal/api/client.go")
	if err != nil {
		t.Fatal(err)
	}
	made := regexp.MustCompile(`http\.NewRequest(WithContext)?\(`).FindAllString(string(src), -1)
	named := strings.Count(string(src), "\tnameRequest(req)\n")
	if len(made) == 0 || len(made) != named {
		t.Fatalf("client.go makes %d requests and names %d", len(made), named)
	}
}

// The server replaces an id its rule refuses, so the two must be one rule.
func TestRequestIDRuleIsTheServers(t *testing.T) {
	server := regexp.MustCompile(`const ID = '/\\A(.+)\\z/';`)
	client := regexp.MustCompile("requestIDPattern = regexp.MustCompile\\(`\\^(.+)\\$`\\)")
	read := func(path string, re *regexp.Regexp) string {
		src, err := os.ReadFile(path)
		if err != nil {
			t.Fatal(err)
		}
		m := re.FindSubmatch(src)
		if m == nil {
			t.Fatalf("no id rule in %s", path)
		}
		return string(m[1])
	}
	if s, c := read(repoPath("api", "v3", "Support", "RequestLog.php"), server), read("../internal/api/request_id.go", client); s != c {
		t.Fatalf("the server takes %s, the client sends %s", s, c)
	}
}
