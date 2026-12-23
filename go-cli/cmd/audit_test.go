package cmd

import (
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

// auditFake answers /audit as the server does: three entries, two to a page.
func auditFake(t *testing.T, answers map[string]string) *[]string {
	t.Helper()
	hits := &[]string{}
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		body, _ := io.ReadAll(r.Body)
		switch r.URL.Path {
		case "/api/versions":
			_, _ = w.Write([]byte(`{"data":{"preferred":"v3","supported":["v3"]}}`))
			return
		case "/api/v3/capabilities":
			_, _ = w.Write([]byte(`{"data":{"principal":{"user_id":4,"roles":["Admin"],"scopes":["*"]}}}`))
			return
		}
		*hits = append(*hits, strings.TrimSpace(r.Method+" "+strings.TrimPrefix(r.URL.RequestURI(), "/api/v3/")+" "+string(body)))
		for match, answer := range answers {
			// "cursor=2" is a later page: the pattern without a cursor is the first one's alone.
			if strings.Contains(r.URL.RequestURI(), match) && (strings.Contains(match, "cursor") || !strings.Contains(r.URL.RawQuery, "cursor")) {
				if strings.HasPrefix(answer, "4") {
					w.WriteHeader(404)
					answer = `{"error":true,"message":"Not found","status":404}`
				}
				_, _ = w.Write([]byte(answer))
				return
			}
		}
		t.Errorf("unexpected request %s", r.URL.RequestURI())
	}))
	t.Cleanup(srv.Close)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key-123456")
	return hits
}

func TestAuditListAllReadsEveryPageOnce(t *testing.T) {
	hits := auditFake(t, map[string]string{
		"cursor=2":            `{"data":[{"seq":3}],"next_cursor":null,"complete":true,"recording":true}`,
		"limit=500&order=asc": `{"data":[{"seq":1},{"seq":2}],"next_cursor":"2","complete":true,"recording":true}`,
		"cursor=9&limit=500":  `{"data":[{"seq":10}],"next_cursor":"9","complete":true,"recording":true}`,
	})
	out, _, err := executeCommand("audit", "list", "--order", "asc", "--entity", "users", "--all", "--json")
	if err != nil {
		t.Fatal(err)
	}
	if got := strings.Join(strings.Fields(out), ""); !strings.Contains(got, `"data":[{"seq":1},{"seq":2},{"seq":3}]`) || !strings.Contains(got, `"next_cursor":null`) {
		t.Errorf("answer %s", got)
	}
	if len(*hits) != 2 {
		t.Errorf("requests %v", *hits)
	}
	if _, _, err := executeCommand("audit", "list", "--cursor", "9", "--all"); err == nil || !strings.Contains(err.Error(), "same cursor") {
		t.Errorf("a cursor given back again: %v", err)
	}
}

func TestAuditListRefusesBeforeAnyRequest(t *testing.T) {
	hits := auditFake(t, nil)
	for _, args := range [][]string{
		{"--limit", "0"}, {"--limit", "501"}, {"--cursor", "x"}, {"--user-id", "me"}, {"--actor-user-id", "-1"},
		{"--surface", "web"}, {"--order", "up"}, {"--entity", ""},
	} {
		_, _, err := executeCommand(append([]string{"audit", "list"}, args...)...)
		if exitCodeForError(err) != ExitValidation {
			t.Errorf("%v: %v", args, err)
		}
	}
	for _, args := range [][]string{{"--days", "5"}, {"--days", "1.5"}, {}} {
		_, _, err := executeCommand(append([]string{"audit", "retention", "set"}, args...)...)
		if exitCodeForError(err) != ExitValidation || hintFor(err) == "" {
			t.Errorf("retention set %v: %v", args, err)
		}
	}
	for _, args := range [][]string{{"--seq", "3"}, {"--hash", strings.Repeat("a", 64)}, {"--seq", "3", "--hash", "abc"}} {
		_, _, err := executeCommand(append([]string{"audit", "verify"}, args...)...)
		if exitCodeForError(err) != ExitValidation || hintFor(err) == "" {
			t.Errorf("verify %v: %v", args, err)
		}
	}
	if len(*hits) != 0 {
		t.Errorf("requests were sent: %v", *hits)
	}
}

func TestAuditVerifyFailsWhenTheLogWasChanged(t *testing.T) {
	auditFake(t, map[string]string{"audit/verify": `{"data":{"intact":false,"problems":["entry 3 was changed after it was sealed"]}}`})
	out, _, err := executeCommand("audit", "verify", "--json")
	if exitCodeForError(err) != ExitServer || !strings.Contains(err.Error(), "entry 3") || hintFor(err) == "" || out != "" {
		t.Errorf("out %q, err %v", out, err)
	}
	auditFake(t, map[string]string{"audit/verify": `{"data":{"problems":[]}}`})
	if _, _, err := executeCommand("audit", "verify"); err == nil {
		t.Error("an answer without intact was taken for yes")
	}
	auditFake(t, map[string]string{"audit/verify": `{"data":{"intact":true,"problems":[],"head":"ab"}}`})
	if out, _, err := executeCommand("audit", "verify", "--json"); err != nil || !strings.Contains(out, `"intact"`) {
		t.Errorf("out %q, err %v", out, err)
	}
}

func TestAuditOnAnOlderInstallSaysWhichVersion(t *testing.T) {
	auditFake(t, map[string]string{"audit": "404"})
	_, _, err := executeCommand("audit", "list")
	if err == nil || !strings.Contains(hintFor(err), "1.9.83") {
		t.Errorf("hint %q", hintFor(err))
	}
}
