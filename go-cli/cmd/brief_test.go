package cmd

import (
	"strings"
	"testing"
)

func TestBriefShowPrintsTheTextOrTheWholeAnswer(t *testing.T) {
	answer := `{"data":{"week":{"from":"2026-12-14"}},"text":"Your week in Prosper202\n\nSpend: $75.00\n"}`
	requests, stdout, _, err := attentionRun(t, 200, answer, "brief", "show")
	if err != nil {
		t.Fatal(err)
	}
	if got := strings.Join(requests, " | "); got != "GET /api/v3/reports/weekly-brief" {
		t.Errorf("requests = %s", got)
	}
	if stdout != "Your week in Prosper202\n\nSpend: $75.00\n" {
		t.Errorf("stdout = %q", stdout)
	}
	_, stdout, _, err = attentionRun(t, 200, answer, "brief", "show", "--json")
	if err != nil || !strings.Contains(stdout, `"2026-12-14"`) {
		t.Errorf("--json: %q, %v", stdout, err)
	}
	_, stdout, _, err = attentionRun(t, 200, `{"data":{}}`, "brief", "show")
	if stdout != "" || exitCodeForError(err) != ExitServer || !strings.Contains(hintFor(err), "--json") {
		t.Errorf("no text: %q, %v, hint %q", stdout, err, hintFor(err))
	}
	_, _, _, err = attentionRun(t, 404, `{"error":true,"message":"Not found","status":404}`, "brief", "show")
	if err == nil || !strings.Contains(hintFor(err), "1.9.80") {
		t.Errorf("an older server: %v, hint %q", err, hintFor(err))
	}
}

func TestBriefStatusAndSetNameTheUserAndSendASwitch(t *testing.T) {
	answer := `{"data":{"enabled":true,"next_at":1798455600,"sent_at":null,"problem":null}}`
	for want, args := range map[string][]string{
		`GET /api/v3/users/4/weekly-brief`:                   {"brief", "status"},
		`GET /api/v3/users/7/weekly-brief`:                   {"brief", "status", "--user-id", "7"},
		`PUT /api/v3/users/4/weekly-brief {"enabled":true}`:  {"brief", "set", "--enabled", "1"},
		`PUT /api/v3/users/7/weekly-brief {"enabled":false}`: {"brief", "set", "--enabled", "0", "--user-id", "7"},
	} {
		requests, _, _, err := attentionRun(t, 200, answer, args...)
		if got := strings.Join(requests, " | "); err != nil || got != want {
			t.Errorf("%v: requests = %s, %v; want %s", args, got, err, want)
		}
	}
	for _, bad := range [][]string{
		{"brief", "set"},
		{"brief", "set", "--enabled", "monday"},
		{"brief", "set", "--enabled", "1", "--user-id", "me"},
		{"brief", "set", "--enable", "1"},
	} {
		requests, stdout, _, err := attentionRun(t, 200, answer, bad...)
		if len(requests) != 0 || stdout != "" || exitCodeForError(err) != ExitValidation || hintFor(err) == "" {
			t.Errorf("%v: %v, %q, %v, hint %q", bad, requests, stdout, err, hintFor(err))
		}
	}
	_, _, _, err := attentionRun(t, 404, `{"error":true,"message":"User not found","status":404}`, "brief", "status", "--user-id", "9")
	if err == nil || !strings.Contains(hintFor(err), "p202 user list") {
		t.Errorf("no such user: %v, hint %q", err, hintFor(err))
	}
}
