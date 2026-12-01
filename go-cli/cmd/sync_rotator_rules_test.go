package cmd

import (
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

// ROTATOR-26: a sync run on this machine wrote a redirector without its
// rules and counted it synced, so the target sent every visitor to its
// default. A redirector with rules is refused by name; one without is written.
func TestLocalSyncRefusesARedirectorWhoseRulesItCannotCarry(t *testing.T) {
	rule := map[string]interface{}{"rule_name": "de", "status": "1", "splittest": "0",
		"criteria":  []interface{}{map[string]interface{}{"type": "country", "statement": "is", "value": "Germany(DE)"}},
		"redirects": []interface{}{map[string]interface{}{"redirect_url": "https://de.example/", "weight": "100", "name": ""}}}
	source := newEntityDataServer(t, map[string][]map[string]interface{}{
		"rotators": {
			{"id": 5, "public_id": "777", "name": "ruled", "default_url": "https://d.example/", "rules": []interface{}{rule}},
			{"id": 6, "public_id": "778", "name": "bare", "default_url": "https://d.example/", "rules": []interface{}{}},
		},
	})
	defer source.Close()
	target, capture := newSyncServer(t, map[string][]map[string]interface{}{})
	defer target.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfigWithProfiles(t, tmp, "source", map[string]map[string]interface{}{
		"source": {"url": source.URL, "api_key": "source-key-123456"},
		"target": {"url": target.URL, "api_key": "target-key-123456"},
	})

	_, _, err := executeCommand("sync", "rotators", "--from", "source", "--to", "target", "--json")
	if err == nil || !strings.Contains(err.Error(), "redirector 5 (public_id 777) has 1 rule(s)") || !strings.Contains(hintFor(err), "set-rules") {
		t.Fatalf("want the redirector refused by name with a next step, got %v (hint %q)", err, hintFor(err))
	}
	if capture.PostCalls != 0 {
		t.Errorf("wrote %d redirector(s) before the refusal: %+v", capture.PostCalls, capture.Writes)
	}

	stdout, _, err := executeCommand("sync", "rotators", "--from", "source", "--to", "target", "--skip-errors", "--json")
	if err == nil || exitCodeForError(err) != ExitPartialFailure {
		t.Fatalf("want a partial failure, got %v", err)
	}
	if capture.PostCalls != 1 || capture.Writes[len(capture.Writes)-1].Body["name"] != "bare" {
		t.Errorf("want only the redirector without rules written, got %+v", capture.Writes)
	}
	if !strings.Contains(stdout, `"failed": 1`) {
		t.Errorf("the run does not count the refused redirector failed:\n%s", stdout)
	}
}

// A redirector whose rules cannot be read fails the read, rather than being
// compared and synced as one with no rules.
func TestARedirectorWhoseRulesCannotBeReadFailsTheRead(t *testing.T) {
	source := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch {
		case r.URL.Path == "/api/v3/rotators":
			_, _ = w.Write([]byte(`{"data":[{"id":5,"public_id":"777","name":"r"}],"pagination":{"total":1,"limit":500,"offset":0}}`))
		case r.URL.Path == "/api/v3/rotators/5":
			w.WriteHeader(500)
			_, _ = w.Write([]byte(`{"message":"Internal server error"}`))
		default:
			_, _ = w.Write([]byte(`{"data":[],"pagination":{"total":0,"limit":500,"offset":0}}`))
		}
	}))
	defer source.Close()
	target, capture := newSyncServer(t, map[string][]map[string]interface{}{})
	defer target.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfigWithProfiles(t, tmp, "source", map[string]map[string]interface{}{
		"source": {"url": source.URL, "api_key": "source-key-123456"},
		"target": {"url": target.URL, "api_key": "target-key-123456"},
	})

	_, _, err := executeCommand("sync", "rotators", "--from", "source", "--to", "target", "--json")
	if err == nil || !strings.Contains(err.Error(), "reading redirector 5's rules") {
		t.Fatalf("want the read to fail naming the redirector, got %v", err)
	}
	if capture.PostCalls+capture.PutCalls != 0 {
		t.Errorf("wrote %+v", capture.Writes)
	}
}
