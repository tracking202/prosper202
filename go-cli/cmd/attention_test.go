package cmd

import (
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

const attentionFull = `{"data":[` +
	`{"id":"alert-12","signal":"alerts","title":"Conversions stopped","message":"Spring \u001b[2JSale stopped","active":true,"page":"tracking202/setup/inbound_log.php","page_label":"See the log","dismissed":false},` +
	`{"id":"alert-9","signal":"alerts","title":"Click IDs missing","message":"Old one","active":false,"page":"x.php","page_label":"Check","dismissed":true}],` +
	`"signals":{"alerts":{"status":"read","items":2,"truncated":true,"reason":null},"google_feed":{"status":"not_permitted","reason":"Needs the setup permission"},` +
	`"postbacks_unsent":{"status":"failed","reason":"Could not be read just now; the server's error log says why"}},"complete":false}`

// attentionRun runs a command against an install that answers every data request with status and answer, and
// returns the data requests with their bodies.
func attentionRun(t *testing.T, status int, answer string, args ...string) (requests []string, stdout, stderr string, err error) {
	t.Helper()
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		body, _ := io.ReadAll(r.Body)
		switch r.URL.Path {
		case "/api/versions":
			_, _ = w.Write([]byte(`{"data":{"preferred":"v3","supported":["v3"]}}`))
		case "/api/v3/capabilities":
			_, _ = w.Write([]byte(`{"data":{"features":{"staged_writes":true},"principal":{"user_id":4,"roles":["Admin"],"scopes":["*"]}}}`))
		default:
			requests = append(requests, strings.TrimSpace(r.Method+" "+r.URL.RequestURI()+" "+string(body)))
			w.WriteHeader(status)
			_, _ = w.Write([]byte(answer))
		}
	}))
	t.Cleanup(srv.Close)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key-123456")
	stdout, stderr, err = executeCommand(args...)
	return requests, stdout, stderr, err
}

func TestAttentionListSaysWhatWasNotChecked(t *testing.T) {
	requests, stdout, stderr, err := attentionRun(t, 200, attentionFull, "attention", "list", "--include-dismissed")
	if err != nil {
		t.Fatal(err)
	}
	if got := strings.Join(requests, " | "); got != "GET /api/v3/dashboard/attention?include_dismissed=1" {
		t.Fatalf("requests = %s", got)
	}
	for _, want := range []string{"alert-12  Conversions stopped\n", "See the log: tracking202/setup/inbound_log.php", "alert-9  Click IDs missing  (ended)  (dismissed)"} {
		if !strings.Contains(stdout, want) {
			t.Errorf("stdout lacks %q:\n%s", want, stdout)
		}
	}
	if strings.Contains(stdout, "\x1b") {
		t.Error("a message's escape sequence reached the terminal")
	}
	want := "There are more alerts than are listed.\n" +
		"Not checked: google_feed (not_permitted). Needs the setup permission.\n" +
		"Not checked: postbacks_unsent (failed). Could not be read just now; the server's error log says why.\n"
	if stderr != want {
		t.Errorf("stderr = %q, want %q", stderr, want)
	}
}

func TestAttentionListSaysNothingIsWrongOnlyWhenEveryCheckWasMade(t *testing.T) {
	_, stdout, _, err := attentionRun(t, 200, `{"data":[],"signals":{"alerts":{"status":"read"}},"complete":true}`, "attention", "list")
	if err != nil || stdout != "Nothing needs attention.\n" {
		t.Errorf("complete: %q, %v", stdout, err)
	}
	_, stdout, stderr, err := attentionRun(t, 200, `{"data":[],"signals":{"alerts":{"status":"failed","reason":"x"}},"complete":false}`, "attention", "list")
	if err != nil || strings.Contains(stdout, "Nothing") || !strings.Contains(stderr, "Not checked: alerts") {
		t.Errorf("incomplete: %q / %q, %v", stdout, stderr, err)
	}
	// An answer that does not say is not one to call empty.
	_, stdout, _, err = attentionRun(t, 200, `{"data":[]}`, "attention", "list")
	if err == nil || stdout != "" || exitCodeForError(err) != ExitServer {
		t.Errorf("no complete: %q, %v", stdout, err)
	}
	_, stdout, _, err = attentionRun(t, 200, attentionFull, "attention", "list", "--json")
	if err != nil || !json.Valid([]byte(stdout)) || !strings.Contains(stdout, `"complete": false`) {
		t.Errorf("--json: %q, %v", stdout, err)
	}
}

func TestAttentionDismissAndRestoreNameTheItem(t *testing.T) {
	for _, act := range []string{"dismiss", "restore"} {
		requests, _, _, err := attentionRun(t, 200, `{"data":{"id":"alert-12","dismissed":true}}`, "attention", act, "alert-12")
		if err != nil {
			t.Fatal(err)
		}
		if got := strings.Join(requests, " | "); got != "POST /api/v3/dashboard/attention/alert-12/"+act {
			t.Errorf("%s requests = %s", act, got)
		}
		requests, _, _, err = attentionRun(t, 200, `{}`, "attention", act, "12")
		if len(requests) != 0 || exitCodeForError(err) != ExitValidation || !strings.Contains(hintFor(err), "p202 attention list") {
			t.Errorf("%s 12: %v, %v, hint %q", act, requests, err, hintFor(err))
		}
		_, _, _, err = attentionRun(t, 404, `{"error":true,"message":"Nothing by that id needs attention now","status":404}`, "attention", act, "alert-1")
		if err == nil || !strings.Contains(hintFor(err), "--include-dismissed") {
			t.Errorf("%s of an unknown id: %v, hint %q", act, err, hintFor(err))
		}
	}
}

func TestAlertSetSendsOnlyWhatItIsGiven(t *testing.T) {
	answer := `{"data":{"enabled":true,"daily_cost_cap":99.5,"delivers_to":{"email":"a@example.com","slack":true},"limits":{"x":1}}}`
	requests, stdout, _, err := attentionRun(t, 200, answer, "alert", "set", "--notify-slack", "0", "--gap-multiple", "8", "--daily-cost-cap", "99.50")
	if err != nil {
		t.Fatal(err)
	}
	if got := strings.Join(requests, " | "); got != `PUT /api/v3/users/4/alert-settings {"daily_cost_cap":99.50,"gap_multiple":8,"notify_slack":false}` {
		t.Errorf("requests = %s", got)
	}
	if strings.Contains(stdout, "limits") {
		t.Errorf("the table shows the limits:\n%s", stdout)
	}
	for _, bad := range [][]string{
		{"alert", "set"},
		{"alert", "set", "--daily-cost-cap", "$150"},
		{"alert", "set", "--daily-cost-cap", "1.234"},
		{"alert", "set", "--enabled", "perhaps"},
		{"alert", "set", "--enabled", "0", "--user-id", "me"},
	} {
		requests, _, _, err := attentionRun(t, 200, answer, bad...)
		if len(requests) != 0 || exitCodeForError(err) != ExitValidation {
			t.Errorf("%v: %v, %v", bad, requests, err)
		}
	}
}

func TestAlertListPassesItsWindowAndSaysThereAreMore(t *testing.T) {
	requests, _, stderr, err := attentionRun(t, 200, `{"data":[{"alert_id":12,"kind":"conversions_stopped"}],"days":90,"limit":1,"truncated":true}`,
		"alert", "list", "--days", "90", "--limit", "1", "--user-id", "7")
	if err != nil {
		t.Fatal(err)
	}
	if got := strings.Join(requests, " | "); got != "GET /api/v3/users/7/alerts?days=90&limit=1" {
		t.Errorf("requests = %s", got)
	}
	if !strings.Contains(stderr, "more alerts in these 90 days") {
		t.Errorf("stderr = %q", stderr)
	}
	_, _, _, err = attentionRun(t, 404, `{"error":true,"message":"User not found","status":404}`, "alert", "get", "--user-id", "7")
	if !strings.Contains(hintFor(err), "p202 user list") {
		t.Errorf("hint = %q", hintFor(err))
	}
}
