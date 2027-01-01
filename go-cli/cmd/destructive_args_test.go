package cmd

import (
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"testing"
)

// recordingServer captures every request the CLI actually sends, so a test can
// assert that a rejected command sent nothing at all.
type recordingServer struct {
	*httptest.Server
	mu       sync.Mutex
	requests []string
}

func newRecordingServer(t *testing.T) *recordingServer {
	t.Helper()
	rs := &recordingServer{}
	rs.Server = httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		rs.mu.Lock()
		rs.requests = append(rs.requests, r.Method+" "+r.URL.Path)
		rs.mu.Unlock()
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(`{"data":{}}`))
	}))
	t.Cleanup(rs.Close)
	return rs
}

func (rs *recordingServer) seen() []string {
	rs.mu.Lock()
	defer rs.mu.Unlock()
	return append([]string(nil), rs.requests...)
}

// A blank positional id used to be interpolated straight into the request path,
// producing a request against the collection endpoint (DELETE campaigns/)
// instead of against a record. Every id-taking mutation must reject it before
// any request leaves the process.
func TestBlankOrNonNumericIDsAreRejectedBeforeAnyRequest(t *testing.T) {
	cases := []struct {
		name string
		args []string
	}{
		{"campaign delete blank", []string{"campaign", "delete", "", "--force"}},
		{"campaign delete whitespace", []string{"campaign", "delete", "   ", "--force"}},
		{"campaign delete non-numeric", []string{"campaign", "delete", "../users", "--force"}},
		{"campaign update blank", []string{"campaign", "update", "", "--aff-campaign-name", "x"}},
		{"rotator delete blank", []string{"rotator", "delete", "", "--force"}},
		{"conversion delete blank", []string{"conversion", "delete", "", "--force"}},
		{"user delete blank", []string{"user", "delete", "", "--force"}},
		{"rotator rule-delete blank rotator", []string{"rotator", "rule-delete", "", "5", "--force"}},
		{"rotator rule-delete blank rule", []string{"rotator", "rule-delete", "5", "", "--force"}},
	}

	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			home := t.TempDir()
			setTestHome(t, home)
			srv := newRecordingServer(t)
			writeTestConfig(t, home, srv.URL, "test-api-key-1234")

			_, _, err := executeCommand(tc.args...)
			if err == nil {
				t.Fatalf("expected a validation error, got nil (requests: %v)", srv.seen())
			}
			// Assert the rejection is specifically about the id. Without this a
			// mistyped command name would satisfy the test for the wrong reason.
			if msg := err.Error(); !strings.Contains(msg, "ID") {
				t.Fatalf("error should name the invalid ID, got %q", msg)
			}
			for _, req := range srv.seen() {
				if strings.HasPrefix(req, "DELETE") || strings.HasPrefix(req, "PUT") {
					t.Fatalf("a mutating request was sent despite the invalid id: %s", req)
				}
			}
		})
	}
}

// answerPrompts feeds answer to every confirmation the test's command asks,
// as a person at a terminal would type it. Without it stdin ends at once,
// which is the unanswered path (TestUnansweredDeletesFailAndSendNothing).
func answerPrompts(t *testing.T, answer string) {
	t.Helper()
	path := filepath.Join(t.TempDir(), "stdin")
	if err := os.WriteFile(path, []byte(answer), 0o600); err != nil {
		t.Fatal(err)
	}
	f, err := os.Open(path)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { f.Close() })
	withStdin(t, f)
}

// Cancelling a delete must not print to stdout: these commands are scripted, and
// "Cancelled." landing in a piped stdout corrupts the caller's data stream.
func TestCancelledDeletesKeepStdoutClean(t *testing.T) {
	cases := []struct {
		name string
		args []string
	}{
		{"campaign delete", []string{"campaign", "delete", "7"}},
		{"rotator delete", []string{"rotator", "delete", "7"}},
		{"conversion delete", []string{"conversion", "delete", "7"}},
		{"user delete", []string{"user", "delete", "7"}},
		{"rotator rule-delete", []string{"rotator", "rule-delete", "7", "9"}},
		{"campaign bulk delete", []string{"campaign", "delete", "--ids", "7,8"}},
		{"rotator bulk delete", []string{"rotator", "delete", "--ids", "7,8"}},
		{"conversion bulk delete", []string{"conversion", "delete", "--ids", "7,8"}},
	}

	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			home := t.TempDir()
			setTestHome(t, home)
			srv := newRecordingServer(t)
			writeTestConfig(t, home, srv.URL, "test-api-key-1234")
			answerPrompts(t, "n\n")

			stdout, stderr, err := executeCommand(tc.args...)
			if err != nil {
				t.Fatalf("cancelling should not be an error: %v", err)
			}
			if strings.Contains(stdout, "Cancelled") {
				t.Fatalf("cancellation notice went to stdout: %q", stdout)
			}
			if !strings.Contains(stderr, "Cancelled") {
				t.Fatalf("cancellation notice missing from stderr: %q", stderr)
			}
			for _, req := range srv.seen() {
				if strings.HasPrefix(req, "DELETE") {
					t.Fatalf("a cancelled delete still sent %s", req)
				}
			}
		})
	}
}

// With nobody to answer — an agent, a script, a closed stdin — a delete that
// asks must fail and say how to answer in advance. It used to print
// "Cancelled." and exit 0, which every caller read as a successful delete.
func TestUnansweredDeletesFailAndSendNothing(t *testing.T) {
	cases := []struct {
		name string
		args []string
	}{
		{"campaign delete", []string{"campaign", "delete", "7"}},
		{"campaign bulk delete", []string{"campaign", "delete", "--ids", "7,8"}},
		{"rotator rule-delete", []string{"rotator", "rule-delete", "7", "9"}},
		{"user role remove", []string{"user", "role", "remove", "7", "2"}},
		{"user apikey delete", []string{"user", "apikey", "delete", "7", "k"}},
		{"goal campaign remove", []string{"goal", "campaign", "remove", "7", "9"}},
		{"identity-key rotate", []string{"user", "identity-key", "rotate", "7"}},
	}
	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			home := t.TempDir()
			setTestHome(t, home)
			srv := newRecordingServer(t)
			writeTestConfig(t, home, srv.URL, "test-api-key-1234")
			answerPrompts(t, "")

			stdout, stderr, err := executeCommand(tc.args...)
			if err == nil {
				t.Fatalf("an unanswered confirmation must fail; stderr = %q", stderr)
			}
			if code := exitCodeForError(err); code != 1 {
				t.Errorf("exit code = %d, want 1", code)
			}
			if !strings.Contains(err.Error(), "nothing was done") {
				t.Errorf("error should say nothing happened: %v", err)
			}
			if hint := hintFor(err); !strings.Contains(hint, "--force") {
				t.Errorf("hint should name --force: %q", hint)
			}
			if strings.TrimSpace(stdout) != "" {
				t.Errorf("stdout must stay empty on failure: %q", stdout)
			}
			for _, req := range srv.seen() {
				if !strings.HasPrefix(req, "GET") {
					t.Fatalf("an unanswered confirmation still sent %s", req)
				}
			}
		})
	}
}

// Deletes that preview also say so in the hint.
func TestUnansweredDeleteHintNamesDryRun(t *testing.T) {
	home := t.TempDir()
	setTestHome(t, home)
	srv := newRecordingServer(t)
	writeTestConfig(t, home, srv.URL, "test-api-key-1234")
	answerPrompts(t, "")

	_, _, err := executeCommand("campaign", "delete", "7")
	if hint := hintFor(err); !strings.Contains(hint, "--dry-run") {
		t.Errorf("hint should name --dry-run: %q", hint)
	}
}

// The confirmation question itself must also stay off stdout.
func TestConfirmationPromptDoesNotWriteToStdout(t *testing.T) {
	home := t.TempDir()
	setTestHome(t, home)
	srv := newRecordingServer(t)
	writeTestConfig(t, home, srv.URL, "test-api-key-1234")
	answerPrompts(t, "n\n")

	stdout, stderr, err := executeCommand("rotator", "rule-delete", "7", "9")
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}
	if strings.Contains(stdout, "[y/N]") {
		t.Fatalf("prompt was written to stdout: %q", stdout)
	}
	if !strings.Contains(stderr, "[y/N]") {
		t.Fatalf("prompt missing from stderr: %q", stderr)
	}
}

// The delete commands now share one runner and differ only in a wording spec.
// Pin the user-visible strings so a spec edit can't silently change the UX the
// old hand-rolled copies had.
func TestDeleteWordingIsPreserved(t *testing.T) {
	cases := []struct {
		name       string
		args       []string
		wantStderr string
	}{
		{"rotator single confirm keeps cascade warning",
			[]string{"rotator", "delete", "7"},
			"Delete rotator 7 and all its rules?"},
		{"rotator bulk confirm keeps cascade warning",
			[]string{"rotator", "delete", "--ids", "7,8"},
			"Delete 2 rotators and all their rules?"},
		{"rule single confirm names the parent rotator",
			[]string{"rotator", "rule-delete", "7", "9"},
			"Delete rule 9 from rotator 7?"},
		{"rule bulk confirm names the parent rotator",
			[]string{"rotator", "rule-delete", "7", "--ids", "9,11"},
			"Delete 2 rules from rotator 7?"},
		{"conversion single success",
			[]string{"conversion", "delete", "7", "--force"},
			"Conversion 7 deleted."},
		{"rule single success names the parent rotator",
			[]string{"rotator", "rule-delete", "7", "9", "--force"},
			"Rule 9 deleted from rotator 7."},
		{"rule bulk summary names the parent rotator",
			[]string{"rotator", "rule-delete", "7", "--ids", "9,11", "--force"},
			"Deleted 2 of 2 rules from rotator 7."},
		{"campaign bulk summary uses the entity plural",
			[]string{"campaign", "delete", "--ids", "7,8", "--force"},
			"Deleted 2 of 2 campaigns"},
	}

	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			home := t.TempDir()
			setTestHome(t, home)
			srv := newRecordingServer(t)
			writeTestConfig(t, home, srv.URL, "test-api-key-1234")
			answerPrompts(t, "n\n")

			_, stderr, err := executeCommand(tc.args...)
			if err != nil {
				t.Fatalf("unexpected error: %v", err)
			}
			if !strings.Contains(stderr, tc.wantStderr) {
				t.Fatalf("stderr = %q, want it to contain %q", stderr, tc.wantStderr)
			}
		})
	}
}

// A key is deleted by itself or by its ref, each at its own path: a key and
// a ref can look alike, so the command never guesses which it was given.
func TestUserAPIKeyDeleteByRef(t *testing.T) {
	ref := strings.Repeat("0a", 32)
	run := func(t *testing.T, args ...string) ([]string, error) {
		t.Helper()
		var seen []string
		srv := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
			seen = append(seen, r.Method+" "+r.URL.Path+"?"+r.URL.RawQuery)
			_, _ = w.Write([]byte(`{"data":{"change_id":"chg_1","status":"staged"}}`))
		}))
		t.Cleanup(srv.Close)
		home := t.TempDir()
		setTestHome(t, home)
		writeTestConfig(t, home, srv.URL, "test-api-key-1234")
		_, _, err := executeCommand(append([]string{"user", "apikey", "delete", "7"}, args...)...)
		return seen, err
	}

	for _, tc := range []struct{ args, want []string }{
		{[]string{"--ref", ref, "--force"}, []string{"DELETE /api/v3/users/7/api-keys/by-ref/" + ref + "?"}},
		{[]string{ref, "--force"}, []string{"DELETE /api/v3/users/7/api-keys/" + ref + "?"}},
		{[]string{"--ref", ref, "--dry-run"}, []string{"DELETE /api/v3/users/7/api-keys/by-ref/" + ref + "?dry_run=1"}},
		{[]string{"--ref", ref, "--staged"}, []string{"DELETE /api/v3/users/7/api-keys/by-ref/" + ref + "?staged=1"}},
	} {
		if seen, err := run(t, tc.args...); err != nil || !slices.Equal(seen, tc.want) {
			t.Errorf("%v sent %v (%v), want %v", tc.args, seen, err, tc.want)
		}
	}

	for _, tc := range []struct {
		args []string
		says string
		hint string
	}{
		{nil, "name the key to delete", "p202 user apikey list 7"},
		{[]string{""}, "name the key to delete", "--ref"},
		{[]string{"k", "--ref", ref}, "not both", ""},
		{[]string{"--ref", ""}, "empty value", "--ref"},
		{[]string{"--ref", strings.ToUpper(ref)}, "64 lower-case hex", "p202 user apikey list 7"},
		{[]string{"--ref", ref + "0"}, "64 lower-case hex", "p202 user apikey list 7"},
	} {
		seen, err := run(t, append(tc.args, "--force")...)
		if err == nil || !strings.Contains(err.Error(), tc.says) || !strings.Contains(hintFor(err), tc.hint) {
			t.Errorf("%q: got %v with hint %q", tc.args, err, hintFor(err))
			continue
		}
		if code := exitCodeForError(err); code != 1 || len(seen) != 0 {
			t.Errorf("%q: exit %d after sending %v", tc.args, code, seen)
		}
	}
}
