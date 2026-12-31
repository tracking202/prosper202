package cmd

import (
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

const trackingHealthAnswer = `{"data":{"status":"attention","summary":"The cron job has never run.","checked_at":1,"checks":[
	{"id":"click","status":"ok","message":"Clicks are arriving.","at":1},{"id":"cron","status":"warning","message":"The cron job has never run.","at":null}],"last_check":null}}`

func TestSetupHealthReadsOnceAndNamesEachCheck(t *testing.T) {
	seen := reviewPlanServer(t, map[string]string{"GET setup/tracking-check": trackingHealthAnswer})
	out, _, err := executeCommand("setup", "health")
	if err != nil {
		t.Fatal(err)
	}
	if len(*seen) != 1 || (*seen)[0].Method != "GET" || (*seen)[0].Path != "/api/v3/setup/tracking-check" || (*seen)[0].Query != "" {
		t.Fatalf("requests = %+v, want one GET /setup/tracking-check", *seen)
	}
	for _, want := range []string{"attention: The cron job has never run.", "Clicks are arriving."} {
		if !strings.Contains(out, want) {
			t.Errorf("output %q does not say %q", out, want)
		}
	}
}

func TestSetupCheckPostsAnEmptyBodyAndSaysEachStep(t *testing.T) {
	seen := reviewPlanServer(t, map[string]string{"POST setup/tracking-check": `{"data":{"status":"failed","failed_step":"postback",
		"domain":"t.example.com","domain_problem":"Connection refused","steps":[{"id":"click","status":"passed","message":"c"},{"id":"postback","status":"failed","message":"HTTP 403"}]}}`})
	out, _, err := executeCommand("setup", "check")
	if err != nil {
		t.Fatalf("a check that failed is an answer, not a failed command: %v", err)
	}
	if len(*seen) != 1 || (*seen)[0].Method != "POST" || (*seen)[0].Body == nil || len((*seen)[0].Body) != 0 {
		t.Fatalf("requests = %+v, want one POST with an empty object", *seen)
	}
	for _, want := range []string{"Tracking check: failed", "HTTP 403", "could not reach its own tracking domain t.example.com", "Connection refused"} {
		if !strings.Contains(out, want) {
			t.Errorf("output %q does not say %q", out, want)
		}
	}
}

func TestSetupCheckSaysToWaitWhenAnotherRuns(t *testing.T) {
	server := httptest.NewServer(withCapabilities(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		w.WriteHeader(http.StatusConflict)
		_, _ = w.Write([]byte(`{"error":true,"status":409,"code":"conflict","message":"Another tracking check is running on this install, and they run one at a time. Nothing was recorded."}`))
	}))
	defer server.Close()
	home := t.TempDir()
	setTestHome(t, home)
	writeTestConfig(t, home, server.URL, "test-key")
	_, _, err := executeCommand("setup", "check")
	if err == nil || !strings.Contains(hintFor(err), "Wait a minute") {
		t.Fatalf("err = %v, hint = %q, want one that says to wait", err, hintFor(err))
	}
}

func TestSetupCheckIsRefusedStaged(t *testing.T) {
	seen := reviewPlanServer(t, nil)
	_, _, err := executeCommand("--staged", "setup", "check")
	if err == nil || !strings.Contains(err.Error(), "--staged cannot apply") || exitCodeForError(err) != ExitValidation {
		t.Fatalf("err = %v (exit %d), want a validation refusal", err, exitCodeForError(err))
	}
	if len(*seen) != 0 {
		t.Fatalf("it sent %+v", *seen)
	}
}

func TestSetupCheckSendsThePastedURLAsItIsAndSaysWhatWasRecorded(t *testing.T) {
	seen := reviewPlanServer(t, map[string]string{"POST setup/tracking-check": `{"data":{"status":"passed","failed_step":null,"domain":"t.example.com","domain_problem":null,
		"steps":[{"id":"url","status":"passed","message":"u"}],"evidence":{"click_id":7,"conversion_id":9,"conversion_amount":1.00,"conversion_currency":"USD"},
		"url":{"endpoint":"gpb","notes":["The URL sends no transaction id."]}}}`})
	const pasted = "https://t.example.com/tracking202/static/gpb.php?amount=#pay#&subid={aff_sub}"
	out, _, err := executeCommand("setup", "check", "--url", pasted)
	if err != nil {
		t.Fatal(err)
	}
	if len(*seen) != 1 || len((*seen)[0].Body) != 1 || (*seen)[0].Body["url"] != pasted {
		t.Fatalf("requests = %+v, want the URL as pasted and nothing else", *seen)
	}
	for _, want := range []string{"conversion 9 on click 7, 1.00 USD", "Note: The URL sends no transaction id."} {
		if !strings.Contains(out, want) {
			t.Errorf("output %q does not say %q", out, want)
		}
	}
}

func TestSetupProgressNamesTheStepsTheLinkAndTheNextCommand(t *testing.T) {
	seen := reviewPlanServer(t, map[string]string{"GET setup/progress": `{"data":{"complete":false,"activated":false,"done":3,"total":5,"next":"click","steps":[
		{"id":"link","done":true,"url":"https://t.example.com/tracking202/redirect/dl.php?t202id=5"},{"id":"click","done":false},{"id":"conversion","done":true,"from":"test"}]}}`})
	out, _, err := executeCommand("setup", "progress")
	if err != nil {
		t.Fatal(err)
	}
	if len(*seen) != 1 || (*seen)[0].Method != "GET" || (*seen)[0].Path != "/api/v3/setup/progress" {
		t.Fatalf("requests = %+v, want one GET /setup/progress", *seen)
	}
	for _, want := range []string{"3 of 5 steps done", "t202id=5", "to do  click", "done   conversion (test)", "Next: open the link once"} {
		if !strings.Contains(out, want) {
			t.Errorf("output %q does not say %q", out, want)
		}
	}
}
