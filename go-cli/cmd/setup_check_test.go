package cmd

import (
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
