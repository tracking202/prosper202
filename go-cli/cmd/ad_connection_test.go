package cmd

import (
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"reflect"
	"strconv"
	"strings"
	"testing"
	"time"

	"p202/internal/api"
)

const adConnectionTestKey = "sk-ads-live-Z9q7Xc2Vb8Nm4Lk1"

// The key goes from a file into the request body and nowhere else: not a
// flag, not stdout. What the server answers is what is printed.
func TestAdConnectionCreateSendsTheKeyFromItsFileAndNeverPrintsIt(t *testing.T) {
	var bodies []map[string]interface{}
	var calls []string
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		calls = append(calls, r.Method+" "+r.URL.Path)
		raw, _ := io.ReadAll(r.Body)
		body := map[string]interface{}{}
		_ = json.Unmarshal(raw, &body)
		bodies = append(bodies, body)
		w.WriteHeader(http.StatusCreated)
		w.Write([]byte(`{"data":{"connection_id":3,"platform":"openai_ads","account":{"id":"adacct_123","name":"Northwind Outfitters","currency":"USD","timezone":"America/New_York"},"credentials_set":{"advertiser_api_key":true,"conversions_api_key":false}}}`))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	keyFile := filepath.Join(tmp, "key.txt")
	if err := os.WriteFile(keyFile, []byte(adConnectionTestKey+"\n"), 0o600); err != nil {
		t.Fatal(err)
	}

	out, _, err := executeCommand("ad-connection", "create", "--api-key-file", keyFile, "--ppc-account-id", "4", "--json")
	if err != nil {
		t.Fatalf("create: %v", err)
	}
	if !reflect.DeepEqual(calls, []string{"POST /api/v3/ad-connections"}) {
		t.Errorf("requests = %v", calls)
	}
	want := map[string]interface{}{"platform": "openai_ads", "api_key": adConnectionTestKey, "ppc_account_id": 4.0}
	if !reflect.DeepEqual(bodies[0], want) {
		t.Errorf("body = %v, want %v", bodies[0], want)
	}
	if strings.Contains(out, adConnectionTestKey) || !strings.Contains(out, "adacct_123") {
		t.Errorf("output must show the account and never the key: %s", out)
	}
}

func TestAdConnectionSetupSendsTheStepsAsked(t *testing.T) {
	var bodies []map[string]interface{}
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		raw, _ := io.ReadAll(r.Body)
		body := map[string]interface{}{}
		_ = json.Unmarshal(raw, &body)
		bodies = append(bodies, body)
		w.Write([]byte(`{"data":{"steps":[{"step":"pixel","outcome":"given","detail":"Using pixel 998877 from Ads Manager."}]}}`))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")

	if _, _, err := executeCommand("ad-connection", "setup", "3", "--skip", "destination", "--event-type", "lead_created",
		"--pixel-id", "998877", "--source-id", "clidsrc_7", "--json"); err != nil {
		t.Fatalf("setup: %v", err)
	}
	want := map[string]interface{}{"skip": []interface{}{"destination"}, "event_types": []interface{}{"lead_created"}, "pixel_id": "998877", "source_id": "clidsrc_7"}
	if !reflect.DeepEqual(bodies[0], want) {
		t.Errorf("body = %v, want %v", bodies[0], want)
	}
}

// Bad input is refused before the server, as a validation error with a next step.
func TestAdConnectionRefusesBadInputBeforeTheServer(t *testing.T) {
	var calls []string
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		calls = append(calls, r.Method+" "+r.URL.Path)
		w.Write([]byte(`{"data":{}}`))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	empty := filepath.Join(tmp, "empty.txt")
	if err := os.WriteFile(empty, []byte("  \n"), 0o600); err != nil {
		t.Fatal(err)
	}

	for name, args := range map[string][]string{
		"no key file":          {"ad-connection", "create"},
		"an empty key file":    {"ad-connection", "create", "--api-key-file", empty},
		"a missing key file":   {"ad-connection", "create", "--api-key-file", filepath.Join(tmp, "nope.txt")},
		"a bad id":             {"ad-connection", "check", "three"},
		"an unknown step":      {"ad-connection", "setup", "3", "--skip", "pixels"},
		"an unknown event":     {"ad-connection", "setup", "3", "--event-type", "purchase"},
		"a source without id":  {"ad-connection", "setup", "3", "--source-id", "clidsrc_7"},
		"two pixel choices":    {"ad-connection", "setup", "3", "--pixel", "clidsrc_1", "--pixel-id", "9"},
		"nothing to update":    {"ad-connection", "update", "3"},
		"both account choices": {"ad-connection", "update", "3", "--ppc-account-id", "4", "--no-ppc-account"},
	} {
		_, _, err := executeCommand(args...)
		if err == nil || exitCodeForError(err) != 1 || hintFor(err) == "" {
			t.Errorf("%s: err %v, exit %d, hint %q", name, err, exitCodeForError(err), hintFor(err))
		}
	}
	if len(calls) != 0 {
		t.Errorf("bad input reached the server: %v", calls)
	}
}

// `destination test --check-sent-at` only reads: its body is the time alone, never real or confirm_counted,
// so a retry cannot send another counted conversion.
func TestDestinationTestCheckSentAtOnlyReads(t *testing.T) {
	var bodies []map[string]interface{}
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		raw, _ := io.ReadAll(r.Body)
		body := map[string]interface{}{}
		_ = json.Unmarshal(raw, &body)
		bodies = append(bodies, body)
		w.Write([]byte(`{"data":{"sent":true,"arrived":false,"state":"not_listed","sent_at":1794849228,"event_type":"order_created","pixel_id":"134500901","connection_id":1,"status_code":null,"message":"OpenAI took the event"}}`))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")

	out, _, err := executeCommand("destination", "test", "3", "--check-sent-at", "1794849228", "--json")
	if err != nil {
		t.Fatalf("test --check-sent-at: %v", err)
	}
	if len(bodies) != 1 || !reflect.DeepEqual(bodies[0], map[string]interface{}{"check_sent_at": float64(1794849228)}) {
		t.Errorf("bodies = %v", bodies)
	}
	if !strings.Contains(out, `"state": "not_listed"`) {
		t.Errorf("the state is printed: %s", out)
	}

	for name, c := range map[string]struct {
		args []string
		hint string
	}{
		"with --real":  {[]string{"destination", "test", "3", "--real", "--check-sent-at", "1794849228"}, "Drop --real"},
		"not positive": {[]string{"destination", "test", "3", "--check-sent-at", "-5"}, "--real`"},
		"zero":         {[]string{"destination", "test", "3", "--check-sent-at", "0"}, "--real`"},
	} {
		before := len(bodies)
		_, _, err := executeCommand(append(c.args, "--json")...)
		if err == nil || exitCodeForError(err) != 1 {
			t.Errorf("%s: want a validation error (exit 1), got %v", name, err)
		}
		if hint := hintFor(err); !strings.Contains(hint, c.hint) {
			t.Errorf("%s: hint %q does not say %q", name, hint, c.hint)
		}
		if len(bodies) != before {
			t.Errorf("%s: nothing may be sent, but %d requests were", name, len(bodies)-before)
		}
	}
}

// A refused check's hint is about the field the server named: the time, the connection's key or the destination.
func TestDestinationTestCheckSentAtHintFollowsTheField(t *testing.T) {
	field := ""
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(http.StatusUnprocessableEntity)
		w.Write([]byte(`{"error":true,"status":422,"message":"Validation failed","field_errors":{"` + field + `":"refused"}}`))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")

	for f, want := range map[string]string{
		"check_sent_at": "sent_at of the answer that --real gave",
		"connection":    "p202 ad-connection update",
		"destination":   "needs a ChatGPT Ads destination",
	} {
		field = f
		_, _, err := executeCommand("destination", "test", "3", "--check-sent-at", "1794849228", "--json")
		if err == nil || exitCodeForError(err) != 1 {
			t.Errorf("%s: want a validation error (exit 1), got %v", f, err)
		}
		if hint := hintFor(err); !strings.Contains(hint, want) {
			t.Errorf("%s: hint %q does not say %q", f, hint, want)
		}
	}
}

// `destination test --real` asks for the real event and its read-back; without it the body is empty.
func TestDestinationTestRealAsksForTheReadBack(t *testing.T) {
	var bodies []map[string]interface{}
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		raw, _ := io.ReadAll(r.Body)
		body := map[string]interface{}{}
		_ = json.Unmarshal(raw, &body)
		bodies = append(bodies, body)
		w.Write([]byte(`{"data":{"sent":true,"arrived":true,"event_type":"order_created","pixel_id":"134500901","connection_id":1,"status_code":200,"message":"OpenAI received the test event"}}`))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")

	out, _, err := executeCommand("destination", "test", "3", "--real", "--json")
	if err != nil {
		t.Fatalf("test --real: %v", err)
	}
	if _, _, err := executeCommand("destination", "test", "3", "--json"); err != nil {
		t.Fatalf("test: %v", err)
	}
	if !reflect.DeepEqual(bodies, []map[string]interface{}{{"real": true, "confirm_counted": true}, {}}) {
		t.Errorf("bodies = %v", bodies)
	}
	if !strings.Contains(out, `"arrived": true`) {
		t.Errorf("the read-back is printed: %s", out)
	}
}

// A command's own hint is for the answer it is true of: where the key is for
// a refused key (a 422 naming api_key), which command lists ids for an
// unknown id (a 404). Any other refusal, a dead server, a refused API key or a
// 500 keeps the hint of its class.
func TestAdConnectionHintsAreForTheAnswerTheyAreTrueOf(t *testing.T) {
	status, field := http.StatusOK, ""
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(status)
		fields := ""
		if field != "" {
			fields = `,"field_errors":{"` + field + `":"refused"}`
		}
		w.Write([]byte(`{"error":true,"message":"refused","status":` + strconv.Itoa(status) + fields + `}`))
	}))
	defer srv.Close()
	deadSrv := httptest.NewServer(http.HandlerFunc(func(http.ResponseWriter, *http.Request) {}))
	dead := deadSrv.URL
	deadSrv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	keyFile := filepath.Join(tmp, "key.txt")
	if err := os.WriteFile(keyFile, []byte(adConnectionTestKey+"\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	const realHint = "--real needs a ChatGPT Ads destination"
	const replaceHint = "Replace the stored key with `p202 ad-connection update 3 --api-key-file"
	commands := map[string]struct {
		args []string
		// the command's own hint by answer: "404", or "422 <field>"
		own map[string]string
	}{
		"create": {[]string{"ad-connection", "create", "--api-key-file", keyFile},
			map[string]string{"422 api_key": advertiserKeyWhere, "422 ppc_account_id": ppcAccountListHint}},
		"get":   {[]string{"ad-connection", "get", "3"}, map[string]string{"404": adConnectionListHint}},
		"check": {[]string{"ad-connection", "check", "3"}, map[string]string{"404": adConnectionListHint}},
		"setup": {[]string{"ad-connection", "setup", "3"},
			map[string]string{"404": adConnectionListHint, "422 api_key": replaceHint}},
		"update": {[]string{"ad-connection", "update", "3", "--api-key-file", keyFile},
			map[string]string{"404": adConnectionListHint, "422 api_key": advertiserKeyWhere, "422 ppc_account_id": ppcAccountListHint}},
		"destination test --real": {[]string{"destination", "test", "3", "--real"},
			map[string]string{"404": destinationListHint, "422 real": realHint}},
	}
	for name, command := range commands {
		for _, c := range []struct {
			what   string
			url    string
			status int
			field  string
			exit   int
		}{
			{"a refused key", srv.URL, http.StatusUnprocessableEntity, "api_key", ExitValidation},
			{"a refused traffic source account", srv.URL, http.StatusUnprocessableEntity, "ppc_account_id", ExitValidation},
			{"a refused real", srv.URL, http.StatusUnprocessableEntity, "real", ExitValidation},
			{"another refused field", srv.URL, http.StatusUnprocessableEntity, "skip", ExitValidation},
			{"an unknown id", srv.URL, http.StatusNotFound, "", ExitValidation},
			{"a refused API key", srv.URL, http.StatusUnauthorized, "", ExitAuth},
			{"a server failure", srv.URL, http.StatusInternalServerError, "", ExitServer},
			{"a dead server", dead, 0, "", ExitNetwork},
		} {
			status, field = c.status, c.field
			writeTestConfig(t, tmp, c.url, "test-key")
			_, _, err := executeCommand(append(command.args, "--json")...)
			if err == nil {
				t.Fatalf("%s, %s: no error", name, c.what)
			}
			if got := exitCodeForError(err); got != c.exit {
				t.Errorf("%s, %s: exit %d, want %d (%v)", name, c.what, got, c.exit, err)
			}
			answer := strconv.Itoa(c.status)
			if c.field != "" {
				answer += " " + c.field
			}
			hint := hintFor(err)
			if own, has := command.own[answer]; has {
				if !strings.Contains(hint, own) {
					t.Errorf("%s, %s: hint = %q, want the command's own %q", name, c.what, hint, own)
				}
				continue
			}
			for _, own := range command.own {
				if strings.Contains(hint, own) {
					t.Errorf("%s, %s: hint = %q holds the command's own %q, which is not true of this answer", name, c.what, hint, own)
				}
			}
			// A 404 the command has no hint of its own for gets the resource's not-found hint.
			if c.status != http.StatusNotFound && (hint == "" || hint != api.HintFor(err)) {
				t.Errorf("%s, %s: hint = %q, want the one api.HintFor has for the class", name, c.what, hint)
			}
			if c.what == "a dead server" && !strings.Contains(hint, "Check the server URL") {
				t.Errorf("%s, %s: hint = %q, want the network hint", name, c.what, hint)
			}
		}
	}
}

// OpenAI not reached or limiting requests is the server's failure to ask, not
// a word about the key: the class's retry hint, never where the key is. A real
// test event is the exception: after an outage it may have been sent and
// counted, so it is not simply sent again.
func TestAdConnectionOpenAiOutageIsNotABadKey(t *testing.T) {
	var status int
	var body string
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		if status == http.StatusTooManyRequests || status == http.StatusServiceUnavailable {
			w.Header().Set("Retry-After", "60")
		}
		w.WriteHeader(status)
		w.Write([]byte(body))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	keyFile := filepath.Join(tmp, "key.txt")
	if err := os.WriteFile(keyFile, []byte(adConnectionTestKey+"\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	upstream := func(code int, reason string) string {
		return `{"error":true,"status":` + strconv.Itoa(code) + `,"message":"OpenAI could not be reached, so the key was not checked and nothing was saved",` +
			`"retry_after_seconds":60,"details":{"upstream":"openai_ads","reason":"` + reason + `"}}`
	}
	commands := map[string][]string{
		"create":                  {"ad-connection", "create", "--api-key-file", keyFile},
		"update":                  {"ad-connection", "update", "3", "--api-key-file", keyFile},
		"check":                   {"ad-connection", "check", "3"},
		"setup":                   {"ad-connection", "setup", "3"},
		"destination test --real": {"destination", "test", "3", "--real"},
	}
	for name, args := range commands {
		for _, c := range []struct {
			what   string
			status int
			body   string
			exit   int
			retry  string
		}{
			{"an outage", http.StatusServiceUnavailable, upstream(503, "unreachable"), ExitServer, "no key was judged"},
			{"an unusable answer", http.StatusBadGateway, upstream(502, "unreadable_answer"), ExitServer, "no key was judged"},
			{"its rate limit", http.StatusTooManyRequests, upstream(429, "rate_limited"), ExitRateLimited, ""},
		} {
			status, body = c.status, c.body
			_, _, err := executeCommand(append(args, "--json")...)
			if err == nil {
				t.Fatalf("%s, %s: no error", name, c.what)
			}
			if got := exitCodeForError(err); got != c.exit {
				t.Errorf("%s, %s: exit %d, want %d (%v)", name, c.what, got, c.exit, err)
			}
			hint := hintFor(err)
			if strings.Contains(hint, advertiserKeyWhere) || strings.Contains(hint, adConnectionListHint) ||
				strings.Contains(hint, "--real needs") || strings.Contains(hint, destinationListHint) {
				t.Errorf("%s, %s: a command's own hint on an outage: %q", name, c.what, hint)
			}
			if name == "destination test --real" && c.status == http.StatusServiceUnavailable {
				if !strings.Contains(hint, "may have been sent") || strings.Contains(hint, c.retry) {
					t.Errorf("%s, %s: hint = %q, want it to say the event may have been sent", name, c.what, hint)
				}
				continue
			}
			if hint == "" || hint != api.HintFor(err) {
				t.Errorf("%s, %s: hint = %q, want the class's", name, c.what, hint)
			}
			if c.retry != "" && !strings.Contains(hint, c.retry) {
				t.Errorf("%s, %s: hint = %q, want %q", name, c.what, hint, c.retry)
			}
		}
	}
	// A key OpenAI refuses is still the caller's to fix.
	status = http.StatusUnprocessableEntity
	body = `{"error":true,"status":422,"message":"OpenAI refused that key","field_errors":{"api_key":"OpenAI refused that key"}}`
	_, _, err := executeCommand("ad-connection", "create", "--api-key-file", keyFile, "--json")
	if err == nil || exitCodeForError(err) != ExitValidation || !strings.Contains(hintFor(err), advertiserKeyWhere) {
		t.Errorf("a refused key: err %v, exit %d, hint %q", err, exitCodeForError(err), hintFor(err))
	}
}

// waitRecorder notes how long the client gives each request it sends.
type waitRecorder struct {
	base  http.RoundTripper
	waits map[string]time.Duration
}

func (w waitRecorder) RoundTrip(r *http.Request) (*http.Response, error) {
	if deadline, ok := r.Context().Deadline(); ok {
		w.waits[r.Method+" "+r.URL.Path] = time.Until(deadline)
	}
	return w.base.RoundTrip(r)
}

// A run, a setup, a real test event and a refit may each take longer on the
// server than an ordinary request is given: the CLI waits for their answer,
// and gives a plain read no longer than before.
func TestCommandsTheServerTakesLongOverWaitForItsAnswer(t *testing.T) {
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		w.Write([]byte(`{"data":{"status":"fitted","run":{"complete":true}}}`))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	waits := map[string]time.Duration{}
	saved := http.DefaultTransport
	t.Cleanup(func() { http.DefaultTransport = saved })
	http.DefaultTransport = waitRecorder{base: saved, waits: waits}

	for _, c := range []struct {
		args    []string
		request string
		long    bool
	}{
		{[]string{"spend", "sync", "run", "1"}, "POST /api/v3/spend-ledger/sync/1/run", true},
		{[]string{"ad-connection", "setup", "1"}, "POST /api/v3/ad-connections/1/setup", true},
		{[]string{"destination", "test", "3", "--real"}, "POST /api/v3/destinations/3/test", true},
		{[]string{"ltv", "payback", "refit"}, "POST /api/v3/reports/payback/learning", true},
		{[]string{"ad-connection", "check", "1"}, "POST /api/v3/ad-connections/1/check", false},
		{[]string{"spend", "sync", "list"}, "GET /api/v3/spend-ledger/sync", false},
	} {
		if _, _, err := executeCommand(append(c.args, "--json")...); err != nil {
			t.Errorf("%v: %v", c.args, err)
			continue
		}
		wait, sent := waits[c.request]
		if !sent || (wait > 2*time.Minute) != c.long {
			t.Errorf("%v: %s waits %s (sent: %v), want longer than 2 minutes: %v", c.args, c.request, wait.Round(time.Second), sent, c.long)
		}
	}
}

// An answer that never came does not say the work was not done, so the hint
// says what may have happened and how to find out. A server that could not be
// connected to did nothing, and keeps the hint about the connection.
func TestALostAnswerSaysWhatMayHaveHappenedAndHowToFindOut(t *testing.T) {
	status := 0
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		if status != 0 {
			w.WriteHeader(status)
			w.Write([]byte(`<html>Gateway Time-out</html>`))
			return
		}
		conn, _, err := w.(http.Hijacker).Hijack()
		if err != nil {
			t.Error(err)
			return
		}
		conn.Close()
	}))
	defer srv.Close()
	deadSrv := httptest.NewServer(http.HandlerFunc(func(http.ResponseWriter, *http.Request) {}))
	dead := deadSrv.URL
	deadSrv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)

	for name, c := range map[string]struct {
		args []string
		want []string
	}{
		"spend sync run": {[]string{"spend", "sync", "run", "4"},
			[]string{"may have written", "p202 spend sync list", "nothing twice"}},
		"ad-connection setup": {[]string{"ad-connection", "setup", "4"},
			[]string{"may still be running", "are kept", "p202 ad-connection get 4"}},
		"destination test --real": {[]string{"destination", "test", "4", "--real"},
			[]string{"may have been sent", "do not send another", "p202 destination deliveries 4 --kind test", "p202 destination test 4 --check-sent-at"}},
		"ltv payback refit": {[]string{"ltv", "payback", "refit"},
			[]string{"may still be running", "p202 ltv payback"}},
	} {
		for _, lost := range []struct{ status, exit int }{{0, ExitNetwork}, {http.StatusGatewayTimeout, ExitServer}} {
			status = lost.status
			writeTestConfig(t, tmp, srv.URL, "test-key")
			_, _, err := executeCommand(append(c.args, "--json")...)
			if err == nil || exitCodeForError(err) != lost.exit {
				t.Errorf("%s, status %d: err %v, exit %d, want %d", name, lost.status, err, exitCodeForError(err), lost.exit)
				continue
			}
			for _, want := range c.want {
				if hint := hintFor(err); !strings.Contains(hint, want) {
					t.Errorf("%s, status %d: hint %q does not say %q", name, lost.status, hint, want)
				}
			}
		}
		writeTestConfig(t, tmp, dead, "test-key")
		_, _, err := executeCommand(append(c.args, "--json")...)
		if hint := hintFor(err); err == nil || !strings.Contains(hint, "p202 config test") || strings.Contains(hint, "may ") {
			t.Errorf("%s, no server: err %v, hint %q, want the connection's", name, err, hint)
		}
	}
}

// The install's own request to OpenAI can be lost after the event went out,
// which the server answers as OpenAI not reached: a second counted event is
// not advised then. A rate limit, or an install that has an upgrade to run,
// sent nothing and keeps the hint of its class.
func TestDestinationTestRealWithNoAnswerFromOpenAIDoesNotAdviseASecondEvent(t *testing.T) {
	status, body := 0, ""
	srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(status)
		w.Write([]byte(body))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")
	const unreached = `{"error":true,"status":503,"message":"OpenAI could not be reached, so no test event was sent: no answer: Operation timed out after 15001 milliseconds. Try again in a minute.","details":{"upstream":"openai_ads","reason":"unreachable"}}`
	for name, c := range map[string]struct {
		args   []string
		status int
		body   string
		exit   int
		may    bool
		want   string
	}{
		"no answer from OpenAI": {[]string{"--real"}, 503, unreached, ExitServer, true, "Ads Manager"},
		"rate limit":            {[]string{"--real"}, 429, `{"error":true,"status":429,"message":"OpenAI is limiting requests, so no test event was sent.","details":{"upstream":"openai_ads","reason":"rate_limited"}}`, ExitRateLimited, false, "run the same command again"},
		"upgrade to run":        {[]string{"--real"}, 503, `{"error":true,"status":503,"code":"upgrade_pending","message":"the database needs an upgrade"}`, ExitServer, false, "202-config/upgrade.php"},
		"reading only":          {[]string{"--check-sent-at", "1794849228"}, 503, unreached, ExitServer, false, "run the same command again"},
	} {
		status, body = c.status, c.body
		_, _, err := executeCommand(append([]string{"destination", "test", "4", "--json"}, c.args...)...)
		hint := hintFor(err)
		if err == nil || exitCodeForError(err) != c.exit || !strings.Contains(hint, c.want) {
			t.Errorf("%s: err %v, exit %d, hint %q, want exit %d and %q", name, err, exitCodeForError(err), hint, c.exit, c.want)
		}
		if strings.Contains(hint, "may have been sent") != c.may || (c.may && strings.Contains(hint, "run the same command again")) {
			t.Errorf("%s: hint %q, want it to say the event may have been sent: %v", name, hint, c.may)
		}
	}
}
