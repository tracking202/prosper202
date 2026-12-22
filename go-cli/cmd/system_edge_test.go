package cmd

import (
	"strings"
	"testing"

	"p202/internal/api"
)

func TestSystemEdgeRefusalsChecksItsPageBeforeAnyRequest(t *testing.T) {
	for _, args := range [][]string{{"--limit", "0"}, {"--limit", "501"}, {"--limit", "05"}, {"--offset", "-1"}, {"--offset", "x"}} {
		seen := updateServer(t, func(updateRequest) (int, string) { return 200, `{"data":[]}` })
		_, _, err := executeCommand(append([]string{"system", "edge", "refusals"}, args...)...)
		assertValidationError(t, err)
		if hintFor(err) == "" || len(*seen) != 0 {
			t.Errorf("%v: hint %q, sent %+v", args, hintFor(err), *seen)
		}
	}
}

func TestSystemEdgeKeyCreateShowsTheKeyOnceAndSaysSo(t *testing.T) {
	seen := updateServer(t, func(updateRequest) (int, string) { return 201, `{"data":{"key":"p202edge_abc","keys":[]}}` })
	stdout, stderr, err := executeCommand("system", "edge", "key", "create", "--json")
	if err != nil {
		t.Fatal(err)
	}
	if len(*seen) != 1 || (*seen)[0].Method != "POST" || (*seen)[0].Path != "/system/edge/key" || len((*seen)[0].Body) != 0 {
		t.Errorf("requests = %+v, want POST /system/edge/key {}", *seen)
	}
	if !strings.Contains(stdout, "p202edge_abc") || strings.Contains(stderr, "p202edge_abc") || !strings.Contains(stderr, "cannot be shown again") {
		t.Errorf("stdout %q, stderr %q", stdout, stderr)
	}
}

func TestSystemEdgeKeyRevokeAsksAndReadsTheCount(t *testing.T) {
	seen := updateServer(t, func(updateRequest) (int, string) { return 200, `{"data":{"revoked":2}}` })
	if _, _, err := executeCommand("system", "edge", "key", "revoke"); err == nil || len(*seen) != 0 {
		t.Errorf("err %v, sent %+v: with nobody to answer, nothing is sent", err, *seen)
	}
	_, stderr, err := executeCommand("system", "edge", "key", "revoke", "--force")
	if err != nil || len(*seen) != 1 || (*seen)[0].Method != "DELETE" || (*seen)[0].Path != "/system/edge/key" {
		t.Fatalf("err %v, requests %+v", err, *seen)
	}
	if !strings.Contains(stderr, "2 edge key(s) revoked") {
		t.Errorf("stderr %q", stderr)
	}

	updateServer(t, func(updateRequest) (int, string) { return 200, `{"data":{"revoked":0}}` })
	if _, stderr, err = executeCommand("system", "edge", "key", "revoke", "--force"); err != nil || !strings.Contains(stderr, "nothing changed") {
		t.Errorf("err %v, stderr %q", err, stderr)
	}
	updateServer(t, func(updateRequest) (int, string) { return 200, `{"data":{}}` })
	if _, _, err = executeCommand("system", "edge", "key", "revoke", "--force"); exitCodeForError(err) != ExitServer {
		t.Errorf("err %v, exit %d: a missing count is not a success", err, exitCodeForError(err))
	}
}

func TestSystemEdgeOnAServerWithoutItNamesTheVersion(t *testing.T) {
	for _, args := range [][]string{{"show"}, {"refusals"}, {"key", "create"}, {"key", "revoke", "--force"}} {
		updateServer(t, func(updateRequest) (int, string) { return 404, `{"error":true,"message":"Not found","status":404}` })
		_, _, err := executeCommand(append([]string{"system", "edge"}, args...)...)
		if err == nil || !strings.Contains(hintFor(err), "1.9.82") {
			t.Errorf("%v: err %v, hint %q", args, err, hintFor(err))
		}
	}
	t.Cleanup(func() { api.SetStagedMode(false) })
}
