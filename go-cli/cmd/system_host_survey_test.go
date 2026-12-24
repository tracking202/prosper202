package cmd

import (
	"reflect"
	"strings"
	"testing"
)

const hostSurveyUnanswered = `{"data":{"answer":null,"answered_at":null,"sent_at":null,"tries":0,"agreed_values":null,` +
	`"values":{"panel":"unknown","container":"no","php":"8.3","database":"mysql-8.0"}}}`

func TestHostSurveyShareSendsTheValuesItReadAndTheOnesFilledIn(t *testing.T) {
	seen := updateServer(t, func(updateRequest) (int, string) { return 200, hostSurveyUnanswered })
	_, errOut, err := executeCommand("system", "host-survey", "share", "--panel", "cpanel", "--force")
	if err != nil {
		t.Fatal(err)
	}
	want := map[string]interface{}{"answer": "yes", "values": map[string]interface{}{
		"panel": "cpanel", "container": "no", "php": "8.3", "database": "mysql-8.0"}}
	if len(*seen) != 2 || (*seen)[0].Method != "GET" || (*seen)[1].Method != "PUT" || !reflect.DeepEqual((*seen)[1].Body, want) {
		t.Errorf("requests = %+v", *seen)
	}
	if !strings.Contains(errOut, "daily cron job sends") {
		t.Errorf("stderr = %q", errOut)
	}
}

func TestHostSurveyShareAsksFirst(t *testing.T) {
	seen := updateServer(t, func(updateRequest) (int, string) { return 200, hostSurveyUnanswered })
	_, errOut, err := executeCommand("system", "host-survey", "share")
	if err == nil || !strings.Contains(hintFor(err), "--force") {
		t.Errorf("no answer: %v / %q", err, hintFor(err))
	}
	if !strings.Contains(errOut, "panel unknown, container no, PHP 8.3, database mysql-8.0") {
		t.Errorf("the values are not shown first: %q", errOut)
	}
	if len(*seen) != 1 || (*seen)[0].Method != "GET" {
		t.Errorf("sent %+v before an answer", *seen)
	}
}

func TestHostSurveyDecline(t *testing.T) {
	seen := updateServer(t, func(updateRequest) (int, string) { return 200, hostSurveyUnanswered })
	if _, _, err := executeCommand("system", "host-survey", "decline"); err != nil {
		t.Fatal(err)
	}
	if len(*seen) != 1 || (*seen)[0].Method != "PUT" || !reflect.DeepEqual((*seen)[0].Body, map[string]interface{}{"answer": "no"}) {
		t.Errorf("requests = %+v", *seen)
	}
}

func TestHostSurveyFailures(t *testing.T) {
	seen := updateServer(t, func(updateRequest) (int, string) { return 200, `{"data":{"values":{"panel":"unknown"}}}` })
	_, _, err := executeCommand("system", "host-survey", "share", "--force")
	if exitCodeForError(err) != ExitServer || hintFor(err) == "" || len(*seen) != 1 {
		t.Errorf("values missing: %v / %q, sent %+v", err, hintFor(err), *seen)
	}
	seen = updateServer(t, func(updateRequest) (int, string) { return 200, hostSurveyUnanswered })
	_, _, err = executeCommand("system", "host-survey", "share", "--panel", "mine", "--force")
	assertValidationError(t, err)
	if len(*seen) != 0 {
		t.Errorf("sent %+v with a panel not listed", *seen)
	}
	updateServer(t, func(updateRequest) (int, string) { return 404, `{"error":true,"status":404,"message":"Not found"}` })
	for _, args := range [][]string{{"show"}, {"share", "--force"}, {"decline"}} {
		_, _, err = executeCommand(append([]string{"system", "host-survey"}, args...)...)
		if !strings.Contains(hintFor(err), "1.9.82") {
			t.Errorf("%v on an older server: hint %q", args, hintFor(err))
		}
	}
}
