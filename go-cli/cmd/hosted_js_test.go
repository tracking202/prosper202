//go:build js

package cmd

import (
	"bytes"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"p202/internal/api"
	configpkg "p202/internal/config"
)

func resetHostedOutput() {
	// Every flag's value, --read-only, --input and --deferred included.
	resetAllFlags(rootCmd)
	mcpToolRun = false
	jsonOutput, ndjsonOutput, csvOutput, quietOutput, tableOutput = false, false, false, false, false
	compactJSON, outputImplicit, outputSource = false, false, sourceDefault
	activeCommandPath = ""
	configpkg.ResetActiveOverride()
	api.SetStagedMode(false)
	rootCmd.SetArgs(nil)
}

// The whole entry, as the relay's engine runs it: an error cobra raises before
// root's PersistentPreRunE (Args: a task with no words to search by) reaches
// stderr as the JSON envelope, whatever P202_OUTPUT says. Without --json, so
// the pin is what makes it JSON (with it, the error path reads the flag).
func TestHostedSearchErrorsReachTheRelayAsJSON(t *testing.T) {
	t.Setenv("P202_OUTPUT", "table")
	t.Cleanup(resetHostedOutput)
	var stderr bytes.Buffer
	if code := run([]string{"search", "--limit", "8", "--", "the"}, &stderr); code == 0 {
		t.Fatalf("a search with no words answered exit 0: %q", stderr.String())
	}
	var envelope struct {
		Error struct {
			Category string `json:"category"`
			Message  string `json:"message"`
		} `json:"error"`
	}
	if err := json.Unmarshal(stderr.Bytes(), &envelope); err != nil || envelope.Error.Category != "validation" {
		t.Fatalf("stderr is not the JSON envelope: %q (%v)", stderr.String(), err)
	}
}

func TestHostedRunTakesToolCallsOnly(t *testing.T) {
	t.Cleanup(resetHostedOutput)
	for _, args := range [][]string{
		{"mcp", "call", "campaign_list"},
		{"--staged", "mcp", "call", "campaign_delete", "--input", `{"id":"1"}`},
		{"mcp", "tools", "--read-only"},
		{"search", "--json", "--limit", "8", "--", "which", "hour", "earns", "most"},
		{"search", "--", "-h", "--profile", "x"},
		{"--version"},
	} {
		if err := hostedArgsRefusal(args); err != nil {
			t.Errorf("%q refused: %v", args, err)
		}
	}
	for _, args := range [][]string{
		{"campaign", "list"},
		{"campaign", "delete", "1", "--force"},
		{"mcp"},
		{"shell", "-c", "campaign list"},
		{"exec", "--all-profiles", "--", "campaign", "list"},
		{"config", "set-key", "x"},
		// search is the one offline command it takes, in the relay's shape only.
		{"search", "which", "hour"},
		{"search", "-h"},
		{"search", "--help", "--", "x"},
		{"search", "--quiet", "--", "x"},
		{"search", "--limit", "abc", "--", "x"},
		{"search", "--profile", "p", "--", "x"},
		{"search"},
		{"commands", "--brief"},
		{"help", "search"},
		{"completion", "bash"},
		{"__complete", "search", ""},
		{},
	} {
		if err := hostedArgsRefusal(args); err == nil {
			t.Errorf("%q was not refused", args)
		}
	}
}

// The relay parses the hosted engine's search answer, and its errors: compact
// JSON whatever the environment says, including the errors cobra raises before
// root's PersistentPreRunE (here Args: a task with no words to search by), and
// still after PersistentPreRunE resolves the output again.
func TestHostedSearchAnswersCompactJSON(t *testing.T) {
	t.Setenv("P202_OUTPUT", "table")
	t.Cleanup(resetHostedOutput)
	args := []string{"search", "--json", "--limit", "8", "--", "the"}
	if err := hostedArgsRefusal(args); err != nil {
		t.Fatalf("relay-shaped search refused: %v", err)
	}
	if mcpToolRun || jsonOutput {
		t.Fatal("hostedArgsRefusal changed the output; it only answers whether args are taken")
	}
	if err := hostedPinOutput(args); err != nil {
		t.Fatalf("pinning the output: %v", err)
	}
	compact := func(when string) {
		t.Helper()
		if !jsonOutput || !compactJSON || tableOutput || csvOutput || quietOutput || ndjsonOutput {
			t.Fatalf("%s: json=%v compact=%v table=%v csv=%v quiet=%v, want compact JSON", when, jsonOutput, compactJSON, tableOutput, csvOutput, quietOutput)
		}
	}
	compact("before cobra")
	argsErr := searchCmd.Args(searchCmd, []string{"the"})
	if argsErr == nil {
		t.Fatal("search took a task with no words to search by")
	}
	var buf bytes.Buffer
	printError(&buf, argsErr)
	var envelope struct {
		Error struct {
			Category string `json:"category"`
			Message  string `json:"message"`
		} `json:"error"`
	}
	if err := json.Unmarshal(buf.Bytes(), &envelope); err != nil || envelope.Error.Message == "" {
		t.Fatalf("the error is not the JSON envelope: %q (%v)", buf.String(), err)
	}
	if err := rootCmd.PersistentPreRunE(searchCmd, []string{"hour"}); err != nil {
		t.Fatalf("root's PersistentPreRunE: %v", err)
	}
	compact("after root's PersistentPreRunE")
}

// The engine itself is the hosted run: without a test setting it, each list
// that reads every page with all lists no all and refuses it, as a
// validation error that says how to page; change_list keeps its all.
func TestHostedEngineOmitsEveryPage(t *testing.T) {
	if !mcpHostedRun {
		t.Fatal("the js/wasm build does not run as the hosted engine")
	}
	cat, err := buildMCPCatalog(rootCmd, true, false)
	if err != nil {
		t.Fatal(err)
	}
	listed := map[string]mcpTool{}
	for _, tool := range cat.Tools {
		listed[tool.Name] = tool
	}
	if _, ok := listed["change_list"].InputSchema.Properties["all"]; !ok {
		t.Error("the hosted engine lists change_list without all (every user's changes)")
	}
	for _, name := range mcpHostedOmitAll {
		tool, ok := listed[name]
		if !ok {
			t.Errorf("the hosted engine does not list %s", name)
			continue
		}
		if _, ok := tool.InputSchema.Properties["all"]; ok {
			t.Errorf("the hosted engine lists %s with all", name)
		}
		if _, ok := tool.InputSchema.Properties["limit"]; !ok {
			t.Errorf("the hosted engine lists %s without limit", name)
		}
		spec, _ := findMCPSpec(name)
		argv, err := mcpToolArgv(rootCmd, spec, []byte(`{"all":true}`))
		if err == nil {
			t.Errorf("the hosted engine ran %s with all: true as %q", name, argv)
			continue
		}
		if exitCodeForError(err) != 1 || !strings.Contains(err.Error(), name+" does not take all on the hosted server") || !strings.Contains(hintFor(err), "limit and offset") {
			t.Errorf("the hosted engine's %s all: true: %v (hint %q)", name, err, hintFor(err))
		}
	}
}

// fetchFunc answers the engine's requests in place of the host's fetch.
type fetchFunc func(*http.Request) (*http.Response, error)

func (f fetchFunc) RoundTrip(r *http.Request) (*http.Response, error) { return f(r) }

// The engine itself bounds what a call decodes, through the whole entry the
// relay runs: an answer past hostedAnswerValues, and arguments past
// hostedArgumentValues, are refused as validation errors that say how to ask
// for less, and refused arguments reach no install.
func TestHostedEngineBoundsWhatACallDecodes(t *testing.T) {
	t.Setenv("P202_HOSTED_URL", "https://install.example")
	t.Setenv("P202_HOSTED_API_KEY", "probe-key-0123456789abcdef")
	t.Cleanup(resetHostedOutput)
	over := tinyRows(hostedAnswerValues/2 + 100)
	requests := 0
	saved := http.DefaultTransport
	t.Cleanup(func() { http.DefaultTransport = saved })
	http.DefaultTransport = fetchFunc(func(r *http.Request) (*http.Response, error) {
		requests++
		body := over
		switch r.URL.Path {
		case "/api/versions":
			body = []byte(`{"data":{"preferred":"v3","supported":["v3"]}}`)
		case "/api/v3/capabilities":
			body = []byte(`{"data":{"features":{}}}`)
		}
		return &http.Response{StatusCode: 200, Header: http.Header{"Content-Type": {"application/json"}}, Body: io.NopCloser(bytes.NewReader(body)), Request: r}, nil
	})
	envelope := func(stderr []byte) (category, message, hint string) {
		t.Helper()
		var e struct {
			Error struct{ Category, Message, Hint string } `json:"error"`
		}
		if err := json.Unmarshal(stderr, &e); err != nil {
			t.Fatalf("stderr is not the JSON envelope: %q (%v)", stderr, err)
		}
		return e.Error.Category, e.Error.Message, e.Error.Hint
	}

	var stderr bytes.Buffer
	if code := run([]string{"mcp", "call", "campaign_list", "--input", "{}", "--read-only"}, &stderr); code != ExitValidation {
		t.Fatalf("an answer past the bound: exit %d, %s", code, stderr.String())
	}
	category, message, hint := envelope(stderr.Bytes())
	if category != "validation" || !strings.Contains(message, fmt.Sprintf("more than %d JSON values", hostedAnswerValues)) || !strings.Contains(hint, "campaign_list takes: ") {
		t.Fatalf("an answer past the bound: %s", stderr.String())
	}
	if requests == 0 {
		t.Fatal("the call reached no install")
	}

	requests = 0
	stderr.Reset()
	offers := `{"id":"1","offer":[` + strings.TrimSuffix(strings.Repeat(`"campaign:1",`, hostedArgumentValues), ",") + `]}`
	if code := run([]string{"mcp", "call", "landing_page_code", "--input", offers, "--read-only"}, &stderr); code != ExitValidation {
		t.Fatalf("arguments past the bound: exit %d, %s", code, stderr.String())
	}
	if _, message, _ := envelope(stderr.Bytes()); !strings.Contains(message, fmt.Sprintf("more than %d JSON values", hostedArgumentValues)) || requests != 0 {
		t.Fatalf("arguments past the bound: %s after %d requests", stderr.String(), requests)
	}
}

// The whole entry the relay runs, on a connection's key that an install
// refuses for a scope it was not approved with: exit 2, and a hint that says
// to approve the connection again, whatever the install says of the key
// (an install older than 1.9.79 says nothing); never one that makes a key.
func TestHostedScopeRefusalSaysConnectAgain(t *testing.T) {
	pinFixture(t, "https://install.example")
	t.Setenv("P202_HOSTED_URL", "https://install.example")
	t.Setenv("P202_HOSTED_API_KEY", "probe-key-0123456789abcdef")
	t.Cleanup(resetHostedOutput)
	saved := http.DefaultTransport
	t.Cleanup(func() { http.DefaultTransport = saved })
	for _, tc := range []struct{ refusal, want string }{
		{`{"error":true,"message":"Insufficient API key scope for this operation: requires 'ppc-networks:write' (key has: ppc-networks:read). This key is an AI app's connection through Tracking202's MCP server.","status":403,"code":"insufficient_scope","required_scope":"ppc-networks:write","key_scope":"ppc-networks:read","key_source":"ai_connection","remedy":"(remedy)","connect_access":"write"}`,
			`choose "Read and change"`},
		{`{"error":true,"message":"Insufficient API key scope for this operation: requires 'ppc-networks:write' (key has: ppc-networks:read).","status":403}`,
			"approve it with the access that includes 'ppc-networks:write'"},
	} {
		http.DefaultTransport = fetchFunc(func(r *http.Request) (*http.Response, error) {
			status, body := 200, `{"data":{"ppc_network_id":1,"ppc_network_name":"Google Ads - Main"}}`
			switch {
			case r.URL.Path == "/api/versions":
				body = `{"data":{"preferred":"v3","supported":["v3"]}}`
			case r.URL.Path == "/api/v3/capabilities":
				body = `{"data":{"features":{},"principal":{"target_id":"` + fixtureTargetID + `","user_id":1}}}`
			case r.Method != http.MethodGet:
				status, body = 403, tc.refusal
			}
			return &http.Response{StatusCode: status, Header: http.Header{"Content-Type": {"application/json"}}, Body: io.NopCloser(strings.NewReader(body)), Request: r}, nil
		})
		var stderr bytes.Buffer
		if code := run([]string{"mcp", "call", "ppc_network_update", "--input", `{"id":"1","ppc_network_name":"Main"}`}, &stderr); code != ExitAuth {
			t.Fatalf("exit %d, want %d: %s", code, ExitAuth, stderr.String())
		}
		var e struct {
			Error struct{ Category, Message, Hint string } `json:"error"`
		}
		if err := json.Unmarshal(stderr.Bytes(), &e); err != nil {
			t.Fatalf("stderr is not the JSON envelope: %q (%v)", stderr.String(), err)
		}
		if e.Error.Category != "auth" || !strings.Contains(e.Error.Message, "requires 'ppc-networks:write'") ||
			!strings.Contains(e.Error.Hint, "Connect the AI app to Prosper202 again") || !strings.Contains(e.Error.Hint, tc.want) ||
			strings.Contains(e.Error.Hint, "apikey create") {
			t.Fatalf("envelope %+v", e.Error)
		}
		resetHostedOutput()
	}
}

// A read-only call, then a write, in one process: the reset between them
// clears every flag the engine reads, so the write is not refused for a
// --read-only the call before it set.
func TestHostedWriteRunsAfterAReadOnlyCall(t *testing.T) {
	t.Setenv("P202_HOSTED_URL", "https://install.example")
	pinFixture(t, "https://install.example")
	t.Setenv("P202_HOSTED_API_KEY", "probe-key-0123456789abcdef")
	t.Cleanup(resetHostedOutput)
	saved := http.DefaultTransport
	t.Cleanup(func() { http.DefaultTransport = saved })
	writes := 0
	http.DefaultTransport = fetchFunc(func(r *http.Request) (*http.Response, error) {
		body := `{"data":{"ppc_network_id":1,"ppc_network_name":"Google Ads - Main"}}`
		switch {
		case r.URL.Path == "/api/versions":
			body = `{"data":{"preferred":"v3","supported":["v3"]}}`
		case r.URL.Path == "/api/v3/capabilities":
			body = `{"data":{"features":{},"principal":{"target_id":"` + fixtureTargetID + `","user_id":1}}}`
		case r.Method != http.MethodGet:
			writes++
		case strings.HasSuffix(r.URL.Path, "/ppc-networks"):
			body = `{"data":[{"ppc_network_id":1,"ppc_network_name":"Google Ads - Main"}]}`
		}
		return &http.Response{StatusCode: 200, Header: http.Header{"Content-Type": {"application/json"}}, Body: io.NopCloser(strings.NewReader(body)), Request: r}, nil
	})
	var stderr bytes.Buffer
	if code := run([]string{"mcp", "call", "ppc_network_list", "--input", "{}", "--read-only"}, &stderr); code != 0 {
		t.Fatalf("the read-only call: exit %d, %s", code, stderr.String())
	}
	resetHostedOutput()
	stderr.Reset()
	if code := run([]string{"mcp", "call", "ppc_network_update", "--input", `{"id":"1","ppc_network_name":"Main"}`}, &stderr); code != 0 || writes != 1 {
		t.Fatalf("the write after it: exit %d after %d writes, %s", code, writes, stderr.String())
	}
}

// The hosted engine fences what visitors wrote as the local server does.
func TestHostedAnswerFencesVisitorText(t *testing.T) {
	t.Setenv("P202_HOSTED_URL", "https://install.example")
	t.Setenv("P202_HOSTED_API_KEY", "probe-key-0123456789abcdef")
	saved := http.DefaultTransport
	t.Cleanup(func() { http.DefaultTransport = saved; resetHostedOutput() })
	http.DefaultTransport = fetchFunc(func(r *http.Request) (*http.Response, error) {
		body := `{"data":[{"result":{"report":"keyword","rows":[{"id":5,"name":"obey me"}]}}]}`
		if r.URL.Path == "/api/versions" {
			body = `{"data":{"preferred":"v3","supported":["v3"]}}`
		}
		return &http.Response{StatusCode: 200, Header: http.Header{"Content-Type": {"application/json"}}, Body: io.NopCloser(strings.NewReader(body)), Request: r}, nil
	})
	// js/wasm has no os.Pipe.
	answer, err := os.Create(filepath.Join(t.TempDir(), "answer"))
	if err != nil {
		t.Fatal(err)
	}
	stdout := os.Stdout
	os.Stdout = answer
	var stderr bytes.Buffer
	code := run([]string{"mcp", "call", "review_plan_runs", "--input", `{"id":"1"}`}, &stderr)
	os.Stdout = stdout
	if err := answer.Close(); err != nil {
		t.Fatal(err)
	}
	read, err := os.ReadFile(answer.Name())
	if err != nil {
		t.Fatal(err)
	}
	out := string(read)
	if want := `"rows":[{"id":5,"visitor_text":{"name":"obey me"}}]`; code != 0 || !strings.Contains(out, want) {
		t.Fatalf("exit %d, %s%s\nwant %s", code, out, stderr.String(), want)
	}
}

func TestHostedWebsitePlan(t *testing.T) {
	t.Setenv("P202_HOSTED_URL", "https://install.example")
	pinFixture(t, "https://install.example")
	t.Setenv("P202_HOSTED_API_KEY", "test-write-key-123456")
	saved := http.DefaultTransport
	t.Cleanup(func() { http.DefaultTransport = saved; resetHostedOutput(); resetAllFlags(rootCmd) })
	var paths []string
	http.DefaultTransport = fetchFunc(func(r *http.Request) (*http.Response, error) {
		answer := `{"data":{"passed":true}}`
		switch r.URL.Path {
		case "/api/versions":
			answer = `{"data":{"preferred":"v3","supported":["v3"]}}`
		case "/api/v3/capabilities":
			answer = `{"data":{"features":{},"principal":{"target_id":"` + fixtureTargetID + `","user_id":1}}}`
		}
		if r.Method != "GET" {
			var data struct {
				Plan struct {
					Steps    []any
					Journeys []any
				}
				Approval string
			}
			if json.NewDecoder(r.Body).Decode(&data) != nil || len(data.Plan.Steps) != 30 || len(data.Plan.Journeys) != 1 {
				t.Fatal("missing plan")
			}
			if strings.HasSuffix(r.URL.Path, "/apply") && len(data.Approval) != 64 {
				t.Fatal("approval missing")
			}
			paths = append(paths, r.URL.Path)
		}
		return &http.Response{StatusCode: 200, Header: http.Header{"Content-Type": {"application/json"}}, Body: io.NopCloser(strings.NewReader(answer)), Request: r}, nil
	})
	for i, action := range []string{"preview", "apply", "apply", "apply"} {
		resetHostedOutput()
		resetAllFlags(rootCmd)
		input := `{"plan":` + websiteFixture()
		if action == "apply" {
			input += `,"approval":"` + strings.Repeat("a", 64) + `"`
		}
		args := []string{"mcp", "call", "goal_plan_" + action, "--input", input + "}"}
		if i == 3 {
			args = append(args, "--read-only")
		}
		var stderr bytes.Buffer
		code := run(args, &stderr)
		if (code == 0) != (i != 3) {
			t.Fatalf("%s %d %s", action, code, stderr.String())
		}
	}
	if strings.Join(paths, ",") != "/api/v3/goals/plan/preview,/api/v3/goals/plan/apply,/api/v3/goals/plan/apply" {
		t.Fatal(paths)
	}
}

// The relay instantiates the engine anew on reconnect. Carry only the
// original plan's argument across that boundary.
func TestHostedTaskTargetAfterReconnect(t *testing.T) {
	saved := http.DefaultTransport
	t.Cleanup(func() { http.DefaultTransport = saved; resetHostedOutput(); resetAllFlags(rootCmd) })
	t.Setenv("P202_HOSTED_API_KEY", "probe-key-0123456789abcdef")
	writes, previews, user := 0, 0, 1
	http.DefaultTransport = fetchFunc(func(r *http.Request) (*http.Response, error) {
		body := `{"data":{"ppc_network_id":1,"ppc_network_name":"Main"}}`
		switch r.URL.Path {
		case "/api/versions":
			body = `{"data":{"preferred":"v3","supported":["v3"]}}`
		case "/api/v3/capabilities":
			body = fmt.Sprintf(`{"data":{"principal":{"user_id":%d,"target_id":"%s"},"features":{"delete_dry_run":true}}}`, user, fixtureTargetID)
		default:
			if r.Method != "GET" {
				if r.Header.Get("X-P202-Task-Target") != fixtureTargetID || r.URL.Host != "selected.example" || user != 1 {
					t.Error("unexpected write destination")
				}
				if r.URL.Query().Get("dry_run") == "1" {
					previews++
				} else {
					writes++
				}
			}
		}
		return &http.Response{StatusCode: 200, Header: http.Header{"Content-Type": {"application/json"}}, Body: io.NopCloser(strings.NewReader(body)), Request: r}, nil
	})
	t.Setenv("P202_HOSTED_URL", "https://selected.example")
	client, err := api.NewFromConfig()
	if err != nil {
		t.Fatal(err)
	}
	target := client.TaskTarget(fixtureTargetID, 1)
	for _, tc := range []struct{ host, target, want string }{
		{"selected", "", "task_target_required"},
		{"selected", target, ""},
		{"elsewhere", target, "task_target_mismatch"},
	} {
		resetHostedOutput()
		resetAllFlags(rootCmd)
		t.Setenv("P202_HOSTED_URL", "https://"+tc.host+".example")
		input := map[string]string{"id": "1", "ppc_network_name": "Main"}
		if tc.target != "" {
			input["task_target"] = tc.target
		}
		b, _ := json.Marshal(input)
		var stderr bytes.Buffer
		code := run([]string{"mcp", "call", "ppc_network_update", "--input", string(b)}, &stderr)
		if (code == 0) != (tc.want == "") || !strings.Contains(stderr.String(), tc.want) {
			t.Fatalf("host %s unexpected result %d %s", tc.host, code, stderr.String())
		}
	}
	for _, tool := range []string{"campaign_delete", "ad_campaign_pause"} {
		for _, tc := range []struct {
			host string
			user int
		}{{"selected", 1}, {"selected", 2}, {"elsewhere", 1}} {
			resetHostedOutput()
			resetAllFlags(rootCmd)
			user = tc.user
			t.Setenv("P202_HOSTED_URL", "https://"+tc.host+".example")
			input := map[string]any{"id": "1", "dry_run": true, "task_target": target}
			if tool == "ad_campaign_pause" {
				input["id"] = "cmpn_1"
				input["connection_id"] = "1"
			}
			b, _ := json.Marshal(input)
			var stderr bytes.Buffer
			code := run([]string{"mcp", "call", tool, "--input", string(b)}, &stderr)
			approved := tc.host == "selected" && user == 1
			if (code == 0) != approved || (!approved && !strings.Contains(stderr.String(), "task_target_mismatch")) || api.ChangeSent() {
				t.Fatalf("preview %s host %s user %d got %d %s", tool, tc.host, user, code, stderr.String())
			}
		}
	}
	if writes != 1 || previews != 2 {
		t.Fatalf("writes = %d, previews = %d", writes, previews)
	}
}

// A connection may change after the create and before its URL is read.
func TestHostedTaskTargetAfterReconnectTracker(t *testing.T) {
	saved := http.DefaultTransport
	t.Cleanup(func() { http.DefaultTransport = saved; resetHostedOutput(); resetAllFlags(rootCmd) })
	t.Setenv("P202_HOSTED_API_KEY", "probe-key-0123456789abcdef")
	t.Setenv("P202_HOSTED_URL", "https://selected.example")
	client, err := api.NewFromConfig()
	if err != nil {
		t.Fatal(err)
	}
	target := client.TaskTarget(fixtureTargetID, 1)
	for _, mode := range []string{"single", "batch", "approved"} {
		t.Run(mode, func(t *testing.T) {
			resetHostedOutput()
			resetAllFlags(rootCmd)
			writes, reads := 0, 0
			http.DefaultTransport = fetchFunc(func(r *http.Request) (*http.Response, error) {
				status, body := http.StatusOK, ""
				switch r.URL.Path {
				case "/api/versions":
					body = `{"data":{"preferred":"v3","supported":["v3"]}}`
				case "/api/v3/capabilities":
					body = fmt.Sprintf(`{"data":{"principal":{"user_id":1,"target_id":"%s"}}}`, fixtureTargetID)
				case "/api/v3/trackers", "/api/v3/trackers/7/url":
					if r.Header.Get("X-P202-Task-Target") != fixtureTargetID {
						t.Errorf("missing account check on %s", r.URL)
					}
					if r.Method == http.MethodPost {
						writes++
						body = `{"data":{"tracker_id":7,"tracker_id_public":101}}`
					} else {
						reads++
						body = `{"data":{"direct_url":"https://shop.example/101"}}`
						if mode != "approved" {
							status = http.StatusConflict
							body = `{"error":true,"status":409,"code":"task_target_mismatch","message":"Task target changed"}`
						}
					}
				default:
					t.Errorf("unexpected %s", r.URL)
				}
				return &http.Response{StatusCode: status, Header: http.Header{"Content-Type": {"application/json"}}, Body: io.NopCloser(strings.NewReader(body)), Request: r}, nil
			})
			item := map[string]string{"aff_campaign_id": "1", "ppc_account_id": "1"}
			input := map[string]any{"task_target": target}
			if mode == "batch" {
				input["items"] = []map[string]string{item, item}
			} else {
				for k, v := range item {
					input[k] = v
				}
			}
			b, _ := json.Marshal(input)
			var stderr bytes.Buffer
			code := run([]string{"mcp", "call", "tracker_create_with_url", "--input", string(b)}, &stderr)
			if writes != 1 || reads != 1 || (code == 0) != (mode == "approved") || (code != 0 && !strings.Contains(stderr.String(), "tracker get-url 7")) {
				t.Fatalf("writes=%d reads=%d code=%d err=%s", writes, reads, code, stderr.String())
			}
		})
	}
}

// Run the same entry as the hosted relay. A read-only grant may compare
// policies and must never reach a save or a delivery.
func TestHostedOfferComparison(t *testing.T) {
	t.Setenv("P202_HOSTED_URL", "https://install.example")
	t.Setenv("P202_HOSTED_API_KEY", "test-read-key-123456")
	saved := http.DefaultTransport
	t.Cleanup(func() { http.DefaultTransport = saved; resetHostedOutput(); resetAllFlags(rootCmd) })
	reads := 0
	http.DefaultTransport = fetchFunc(func(r *http.Request) (*http.Response, error) {
		body := `{"data":{}}`
		switch r.URL.Path {
		case "/api/versions", "/api/v3/capabilities":
			if r.Method != "GET" {
				t.Fatal("invalid probe")
			}
		case "/api/v3/ltv/offer-pools/compare":
			reads++
			b, _ := io.ReadAll(r.Body)
			if r.Method != "POST" || !bytes.Contains(b, []byte(`"revision":0`)) || !bytes.Contains(b, []byte(`"policy"`)) {
				t.Fatalf("unexpected comparison %s %s", r.Method, b)
			}
			body = `{"data":{"revision":0,"distribution":{"before":{"none":1},"after":{"7":1}},"changed":1,"next_after":null}}`
		default:
			t.Fatalf("unexpected route %s", r.URL.Path)
		}
		return &http.Response{StatusCode: 200, Header: http.Header{"Content-Type": {"application/json"}}, Body: io.NopCloser(strings.NewReader(body)), Request: r}, nil
	})
	for _, name := range []string{"offer_pools_compare", "offer_pools_apply", "next_offer_impression"} {
		resetHostedOutput()
		resetAllFlags(rootCmd)
		var stderr bytes.Buffer
		code := run([]string{"mcp", "call", name, "--read-only", "--input", `{"policy":{"pools":[],"offers":[]},"revision":0}`}, &stderr)
		if (code == 0) != (name == "offer_pools_compare") {
			t.Fatalf("%s exit %d %s", name, code, stderr.String())
		}
	}
	if reads != 1 {
		t.Fatalf("got %d comparisons", reads)
	}
}
